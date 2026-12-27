<?php

namespace wedevstudios\quickforms\commerce;

use Craft;
use craft\commerce\elements\Order;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use Throwable;

/**
 * Craft Commerce, as plain values: product types, the variants a form offers, and the visitor's cart. The only
 * class that names Commerce's classes, and only after {@see isAvailable()}, so nothing loads them when Commerce
 * is absent.
 */
class Cart
{
    /** How long a post waits for another request that's changing the same cart. */
    private const LOCK_SECONDS = 5;

    public function isAvailable(): bool
    {
        return class_exists(Commerce::class) && Craft::$app->getPlugins()->isPluginEnabled('commerce');
    }

    /**
     * Product types by UID, for the builder.
     *
     * @return array<string, string>
     */
    public function productTypes(): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        $types = [];
        foreach (Commerce::getInstance()->getProductTypes()->getAllProductTypes() as $type) {
            $types[(string)$type->uid] = (string)$type->name;
        }

        return $types;
    }

    /**
     * The variants a site sells, of one product type or all, that can be bought now: live, available and with a
     * price.
     *
     * @return list<array{id: int, label: string, product: string, variant: string, sku: string, price: string}>
     */
    public function variants(?string $productTypeUid, int $siteId): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        $query = Product::find()->siteId($siteId)->status('live')->orderBy(['elements_sites.title' => SORT_ASC])->limit(200);
        if ($productTypeUid !== null && $productTypeUid !== '') {
            $type = Commerce::getInstance()->getProductTypes()->getProductTypeByUid($productTypeUid);
            if ($type === null) {
                return [];
            }
            $query->typeId($type->id);
        }
        $variants = [];
        foreach ($query->all() as $product) {
            /** @var Product $product */
            $own = $product->getVariants();
            foreach ($own as $variant) {
                if ($variant->getStatus() !== Variant::STATUS_ENABLED || !$variant->getIsAvailable() || $variant->getSalePrice() === null) {
                    continue;
                }
                $variants[] = $this->describe($variant, count($own) > 1);
            }
        }

        return $variants;
    }

    /**
     * One variant, if a site sells it now, of the product type given.
     *
     * @return array{id: int, label: string, product: string, variant: string, sku: string, price: string}|null
     */
    public function variant(int $id, ?string $productTypeUid, int $siteId): ?array
    {
        foreach ($this->variants($productTypeUid, $siteId) as $variant) {
            if ($variant['id'] === $id) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * Puts a variant in the visitor's cart, with the answers as the line item's options. Returns the order's
     * number, or null when Commerce turns it down (out of stock, say).
     *
     * @param array<string, string> $options
     * @return array{orderId: int, number: string, reference: string|null}|null
     */
    public function add(int $variantId, int $qty, array $options, string $note = ''): ?array
    {
        if (!$this->isAvailable()) {
            return null;
        }
        $commerce = Commerce::getInstance();
        $cart = $commerce->getCarts()->getCart(true);
        // As Commerce's own cart controller does: one request changes a cart at a time.
        $mutex = Craft::$app->getMutex();
        $lock = 'order:' . $cart->number;
        if (!$mutex->acquire($lock, self::LOCK_SECONDS)) {
            return null;
        }
        try {
            $lineItem = $commerce->getLineItems()->resolveLineItem($cart, $variantId, $options);
            $lineItem->qty = $lineItem->id ? $lineItem->qty + $qty : $qty;
            if ($note !== '') {
                $lineItem->note = $note;
            }
            $cart->addLineItem($lineItem);
            if (!$cart->validate(null, false) || !Craft::$app->getElements()->saveElement($cart, false)) {
                Craft::warning('Commerce didn’t take a form’s line item: ' . implode(' ', $cart->getErrorSummary(true)), 'quick-forms');

                return null;
            }
        } catch (Throwable $e) {
            Craft::warning("Couldn’t add a form’s line item to the cart: {$e->getMessage()}", 'quick-forms');

            return null;
        } finally {
            $mutex->release($lock);
        }

        return ['orderId' => (int)$cart->id, 'number' => (string)$cart->number, 'reference' => $cart->reference];
    }

    /**
     * The control panel's page of an order, or null.
     */
    public function orderUrl(int $orderId): ?string
    {
        if (!$this->isAvailable()) {
            return null;
        }
        $order = Order::find()->id($orderId)->isCompleted(null)->one();

        return $order?->getCpEditUrl();
    }

    /**
     * @return array{id: int, label: string, product: string, variant: string, sku: string, price: string}
     */
    private function describe(Variant $variant, bool $named): array
    {
        $product = (string)$variant->getOwner()?->title;
        $title = (string)$variant->title;
        $price = (string)$variant->salePriceAsCurrency;

        return [
            'id' => (int)$variant->id,
            'label' => ($named && $title !== '' && $title !== $product ? "$product – $title" : $product) . ", $price",
            'product' => $product,
            'variant' => $title,
            'sku' => (string)$variant->getSku(),
            'price' => $price,
        ];
    }
}
