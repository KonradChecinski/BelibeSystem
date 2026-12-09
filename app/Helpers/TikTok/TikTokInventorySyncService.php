<?php

namespace App\Helpers\TikTok;

use App\Models\Products\Product;
use App\Models\TikTok\TiktokProduct;
use App\Models\TikTok\TiktokProductSku;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Service responsible for synchronizing inventory (Product.available_b2c) and prices with TikTok Shop.
 * Designed for Stage 1 (update offers) and Stage 2 (periodic stock sync of changed SKUs).
 */
class TikTokInventorySyncService
{
    public function __construct(
        protected TikTokProductPublisher $publisher,
        protected TikTokProductMapper $mapper
    )
    {
    }

    /**
     * Synchronize inventory for a collection of local Product variants grouped by their published TikTok product.
     * Uses POST /product/202309/products/{product_id}/inventory/update via laraditz/tiktok.
     */
    public function syncInventoryForProducts(Collection $products, ?string $shopId = null): void
    {
        $warehouseId = $this->mapper->resolveWarehouseId($shopId);
        if ($warehouseId === '') {
            throw new \InvalidArgumentException('Brak skonfigurowanego identyfikatora magazynu TikTok (TIKTOK_WAREHOUSE_ID).');
        }

        $tiktok = $this->publisher->resolveTikTokClient($shopId);

        $products->loadMissing(['tiktokSku', 'color.tiktokProduct']);

        $groupedByTiktokProduct = $products->groupBy(function (Product $product) {
            return $product->tiktokSku?->product_id ?? $product->color?->tiktokProduct?->id ?? '';
        });

        foreach ($groupedByTiktokProduct as $tiktokProductId => $productGroup) {
            $tiktokProductId = (string) $tiktokProductId;
            if ($tiktokProductId === '' || $this->publisher->isPlaceholderId($tiktokProductId)) {
                continue;
            }

            $skusPayload = [];
            /** @var Collection<int, TiktokProductSku> $skusToUpdate */
            $skusToUpdate = collect();

            foreach ($productGroup as $product) {
                $sku = $product->tiktokSku;
                if (!$sku || empty($sku->id)) {
                    continue;
                }

                $available = max(0, (int)$product->available_b2c);

                $skusPayload[] = [
                    'id' => (string)$sku->id,
                    'inventory' => [
                        [
                            'warehouse_id' => $warehouseId,
                            'quantity' => $available,
                        ],
                    ],
                ];

                $skusToUpdate->push(['sku' => $sku, 'quantity' => $available]);
            }

            if (empty($skusPayload)) {
                continue;
            }

            try {
                $tiktok->product()->updateInventory(
                    params: ['product_id' => (string)$tiktokProductId],
                    body: ['skus' => $skusPayload]
                );
            } catch (Throwable $e) {
                if ($this->publisher->isRemoteProductDeletedOrMissingError($e)) {
                    $staleProduct = TiktokProduct::withTrashed()->find((string)$tiktokProductId);
                    if ($staleProduct) {
                        $this->publisher->purgeDeletedRemoteProduct($staleProduct);
                    }

                    $colorIdsToRepublish = $productGroup
                        ->filter(fn (Product $p) => (bool)$p->show_in_tiktok && !empty($p->product_model_color_id))
                        ->pluck('product_model_color_id')
                        ->unique();

                    foreach ($colorIdsToRepublish as $colorId) {
                        \App\Jobs\TikTok\TikTokPublishProductColor::dispatch((int)$colorId, $shopId);
                    }

                    continue;
                }

                throw $e;
            }

            foreach ($skusToUpdate as $item) {
                /** @var TiktokProductSku $skuRecord */
                $skuRecord = $item['sku'];
                $skuRecord->update([
                    'last_synced_quantity' => $item['quantity'],
                    'inventory' => [
                        [
                            'warehouse_id' => $warehouseId,
                            'quantity' => $item['quantity'],
                        ],
                    ],
                ]);
            }

            TiktokProduct::where('id', (string) $tiktokProductId)->update([
                'last_synced_at' => now(),
                'last_sync_error' => null,
            ]);
        }
    }
}

