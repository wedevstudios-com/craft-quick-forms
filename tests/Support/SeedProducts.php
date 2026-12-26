<?php

namespace wedevstudios\quickforms\tests\Support;

use Craft;
use craft\base\ElementInterface;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\models\ProductType;
use craft\commerce\models\ProductTypeSite;
use craft\commerce\models\SiteStore;
use craft\commerce\Plugin as Commerce;
use craft\commerce\records\SiteStore as SiteStoreRecord;
use DateTime;
use RuntimeException;

/**
 * The seed project's Craft Commerce part (Craft 5 only): a ticket product with two variants, for the
 * add-to-cart field.
 */
final class SeedProducts
{
    public static function structure(): void
    {
        $siteSettings = [];
        $stores = Commerce::getInstance()->getStores();
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            if (!SiteStoreRecord::find()->where(['siteId' => $site->id])->exists()) {
                $stores->saveSiteStore(new SiteStore(['siteId' => $site->id, 'storeId' => $stores->getPrimaryStore()->id, 'uid' => $site->uid]));
            }
            $siteSettings[$site->id] = new ProductTypeSite(['siteId' => $site->id, 'hasUrls' => true, 'uriFormat' => 'shop/{slug}', 'template' => 'qf/entry']);
        }
        $type = new ProductType(['name' => 'Tickets', 'handle' => 'qfTickets', 'hasVariantTitleField' => true, 'maxVariants' => null]);
        $type->setSiteSettings($siteSettings);
        if (!Commerce::getInstance()->getProductTypes()->saveProductType($type)) {
            throw new RuntimeException('Product type could not be saved: ' . json_encode($type->getErrors()));
        }
    }

    public static function content(): void
    {
        $product = new Product();
        $product->typeId = Commerce::getInstance()->getProductTypes()->getProductTypeByHandle('qfTickets')->id;
        $product->title = 'Workshop ticket';
        $product->slug = 'workshop-ticket';
        $product->postDate = new DateTime('2026-03-02 09:00:00');
        $variants = [];
        foreach (['Standard' => 25, 'Concession' => 15] as $kind => $price) {
            $variant = new Variant();
            $variant->title = $kind;
            $variant->sku = 'TICKET-' . strtoupper($kind);
            $variant->basePrice = $price;
            $variant->inventoryTracked = false;
            $variants[] = $variant;
        }
        $product->setVariants($variants);
        // As the control panel's form does; without it Commerce saves the product alone.
        $product->setDirtyAttributes(['variants']);
        SeedProject::save($product);
    }

    public static function remove(): void
    {
        $types = Commerce::getInstance()->getProductTypes();
        if ($type = $types->getProductTypeByHandle('qfTickets')) {
            $types->deleteProductTypeById($type->id);
        }
    }

    public static function ticket(int $siteId): ?ElementInterface
    {
        return Product::find()->type('qfTickets')->slug('workshop-ticket')->siteId($siteId)->one();
    }
}
