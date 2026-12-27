<?php

namespace wedevstudios\quickforms\fields;

use Craft;
use wedevstudios\quickforms\Plugin;

/**
 * A product from Craft Commerce that goes into the visitor's cart when the form is sent, with the other answers
 * as the line item's options. Visitors choose one of the variants the site sells now, of one product type or any,
 * and how many when the field asks. The answer keeps the variant's ID, the number and what it was called then.
 *
 * Commerce does the rest: the price, stock and checkout. The cart's order number is kept with the submission.
 */
class Product extends FieldType
{
    public static function type(): string
    {
        return 'product';
    }

    public static function displayName(): string
    {
        return Craft::t('quick-forms', 'Add to cart');
    }

    public static function group(): string
    {
        return 'advanced';
    }

    /** Only where Commerce is installed. */
    public static function isAvailable(): bool
    {
        return Plugin::getInstance()->getCart()->isAvailable();
    }

    public static function settings(): array
    {
        return [
            'productType' => ['type' => 'string', 'max' => 36, 'default' => ''],
            'placeholder' => ['type' => 'string', 'max' => 255, 'default' => '', 'translatable' => true],
            'quantity' => ['type' => 'bool', 'default' => false],
            'maxQuantity' => ['type' => 'int', 'min' => 1, 'max' => 99, 'default' => 10],
        ];
    }

    public static function validateSettings(array $settings): array
    {
        $cart = Plugin::getInstance()->getCart();
        if (!$cart->isAvailable()) {
            return ['productType' => Craft::t('quick-forms', 'Craft Commerce isn’t installed, so this field can’t take products.')];
        }
        if ($settings['productType'] !== '' && !isset($cart->productTypes()[$settings['productType']])) {
            return ['productType' => Craft::t('quick-forms', 'This product type is gone. Choose another.')];
        }

        return [];
    }

    /** Conditions can't look at it: what's on sale changes. */
    public static function valueKind(): string
    {
        return 'none';
    }

    public static function inputTemplate(): string
    {
        return 'product';
    }

    /**
     * The variants visitors can choose from on a site.
     *
     * @return list<array{id: int, label: string, product: string, variant: string, sku: string, price: string}>
     */
    public function variants(int $siteId): array
    {
        return Plugin::getInstance()->getCart()->variants($this->productType(), $siteId);
    }

    /**
     * `{variant, qty}`, with `name`, `sku` and `price` when the variant is one the site sells now.
     */
    public function normalizeValue(mixed $raw): mixed
    {
        $variant = is_array($raw) ? ($raw['variant'] ?? null) : $raw;
        if (!is_scalar($variant) || preg_match('/^\d{1,10}$/', trim((string)$variant)) !== 1) {
            return null;
        }
        $qty = $this->setting('quantity') && is_array($raw) && isset($raw['qty']) && is_scalar($raw['qty']) ? trim((string)$raw['qty']) : '1';
        $value = ['variant' => (int)$variant, 'qty' => preg_match('/^\d{1,3}$/', $qty) === 1 ? (int)$qty : 0];
        $site = Craft::$app->getSites()->getCurrentSite();
        $found = Plugin::getInstance()->getCart()->variant($value['variant'], $this->productType(), (int)$site->id);
        if ($found !== null) {
            $value += ['name' => $found['variant'] !== '' && $found['variant'] !== $found['product'] ? "{$found['product']} – {$found['variant']}" : $found['product'], 'sku' => $found['sku'], 'price' => $found['price']];
        } elseif (is_array($raw) && isset($raw['name']) && is_string($raw['name'])) {
            // A stored answer whose product isn't sold any more keeps what it was called. A post that names a
            // product this way is refused by checkValue().
            $value += array_filter(['name' => $raw['name'], 'sku' => $raw['sku'] ?? null, 'price' => $raw['price'] ?? null], 'is_string');
        }

        return $value;
    }

    protected function checkValue(mixed $value): array
    {
        // Only a variant the field sells now, whatever else the answer says: a post can name any product.
        $site = Craft::$app->getSites()->getCurrentSite();
        if (!is_array($value) || !isset($value['variant']) || Plugin::getInstance()->getCart()->variant((int)$value['variant'], $this->productType(), (int)$site->id) === null) {
            return [Craft::t('quick-forms', 'Choose one of the products in “{label}”.', ['label' => $this->label()])];
        }
        $max = (int)$this->setting('maxQuantity');
        if ($value['qty'] < 1 || $value['qty'] > $max) {
            return [Craft::t('quick-forms', 'Choose between 1 and {max, number} in “{label}”.', ['label' => $this->label(), 'max' => $max])];
        }

        return [];
    }

    public function valueAsText(mixed $value): string
    {
        if (!is_array($value) || !isset($value['variant'])) {
            return '';
        }
        $name = (string)($value['name'] ?? '#' . $value['variant']);

        return (int)($value['qty'] ?? 1) > 1 ? "$name × {$value['qty']}" : $name;
    }

    public function logicValue(mixed $value): mixed
    {
        return $this->valueAsText($value);
    }

    private function productType(): ?string
    {
        $uid = (string)$this->setting('productType');

        return $uid !== '' ? $uid : null;
    }
}
