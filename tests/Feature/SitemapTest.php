<?php

namespace Tests\Feature;

use App\Http\Controllers\PageController;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use SimpleXMLElement;
use Tests\TestCase;

class SitemapTest extends TestCase
{
    use RefreshDatabase;

    public function test_sitemap_index_returns_valid_xml_with_sub_sitemaps(): void
    {
        $response = $this->get('/sitemap.xml');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/xml; charset=utf-8');

        $locs = $this->extractLocs($response->getContent(), 'sitemap');

        $this->assertContains(route('sitemap.pages'), $locs);
        $this->assertContains(route('sitemap.categories'), $locs);
        $this->assertContains(route('sitemap.products.page', ['page' => 1]), $locs);
    }

    public function test_pages_sitemap_contains_storefront_and_policy_pages(): void
    {
        $response = $this->get('/sitemap-pages.xml');

        $response->assertOk();
        $locs = $this->extractLocs($response->getContent(), 'url');

        $this->assertContains(route('home'), $locs);
        $this->assertContains(route('shop'), $locs);
        $this->assertContains(route('shop', ['flash_sale' => 1]), $locs);
        $this->assertContains(route('contact'), $locs);
        $this->assertContains(route('track'), $locs);

        foreach (array_keys(PageController::PAGE_TITLES) as $slug) {
            $this->assertContains(route('page', $slug), $locs);
        }
    }

    public function test_categories_sitemap_includes_only_active_categories_and_valid_images(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('categories/electronics.jpg', 'fake');

        $active = Category::create([
            'name_en' => 'Electronics & Gadgets',
            'slug' => 'electronics',
            'image' => 'categories/electronics.jpg',
            'is_active' => true,
        ]);

        Category::create([
            'name_en' => 'Hidden Category',
            'slug' => 'hidden-category',
            'is_active' => false,
        ]);

        $response = $this->get('/sitemap-categories.xml');

        $response->assertOk();
        $content = $response->getContent();
        $xml = new SimpleXMLElement($content);
        $locs = $this->extractLocs($content, 'url');

        $this->assertContains(route('shop', ['category' => $active->slug]), $locs);
        $this->assertNotContains(route('shop', ['category' => 'hidden-category']), $locs);

        $imageNodes = $xml->url[0]->children('image', true);
        $this->assertSame(url('/storage/categories/electronics.jpg'), (string) $imageNodes->image->loc);
        $this->assertSame('Electronics & Gadgets', (string) $imageNodes->image->title);
    }

    public function test_products_sitemap_includes_only_active_products_and_images_and_404s_out_of_range(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('products/phone-main.jpg', 'fake');
        Storage::disk('public')->put('products/phone-gallery.jpg', 'fake');
        Storage::disk('public')->put('products/phone-demo.mp4', 'fake');

        $category = Category::create([
            'name_en' => 'Phones',
            'slug' => 'phones',
            'is_active' => true,
        ]);

        $activeProduct = Product::create([
            'category_id' => $category->id,
            'name' => 'Smart Phone X & Pro',
            'slug' => 'smart-phone-x-pro',
            'main_image' => 'products/phone-main.jpg',
            'price' => 19999,
            'stock' => 10,
            'is_featured' => true,
            'is_active' => true,
        ]);

        ProductImage::create([
            'product_id' => $activeProduct->id,
            'path' => 'products/phone-gallery.jpg',
            'sort_order' => 1,
        ]);

        ProductImage::create([
            'product_id' => $activeProduct->id,
            'path' => 'products/phone-demo.mp4',
            'sort_order' => 2,
        ]);

        Product::create([
            'category_id' => $category->id,
            'name' => 'Draft Product',
            'slug' => 'draft-product',
            'price' => 500,
            'stock' => 5,
            'is_active' => false,
        ]);

        $response = $this->get('/sitemap-products.xml');
        $response->assertOk();

        $xml = new SimpleXMLElement($response->getContent());
        $locs = $this->extractLocs($response->getContent(), 'url');

        $this->assertContains(route('product.show', $activeProduct), $locs);
        $this->assertNotContains(url('/product/draft-product'), $locs);

        $imageLocs = [];
        foreach ($xml->url[0]->children('image', true)->image as $img) {
            $imageLocs[] = (string) $img->loc;
        }

        $this->assertContains(url('/storage/products/phone-main.jpg'), $imageLocs);
        $this->assertContains(url('/storage/products/phone-gallery.jpg'), $imageLocs);
        $this->assertNotContains(url('/storage/products/phone-demo.mp4'), $imageLocs);

        $this->get('/sitemap-products-1.xml')->assertOk();
        $this->get('/sitemap-products-99.xml')->assertNotFound();
    }

    public function test_sitemap_cache_invalidates_when_product_is_created_or_updated(): void
    {
        $this->get('/sitemap-products.xml')
            ->assertOk()
            ->assertDontSee('fresh-widget');

        Product::create([
            'name' => 'Fresh Widget',
            'slug' => 'fresh-widget',
            'price' => 250,
            'stock' => 3,
            'is_active' => true,
        ]);

        $this->get('/sitemap-products.xml')
            ->assertOk()
            ->assertSee('fresh-widget');
    }

    public function test_layout_head_includes_xml_sitemap_link(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('<link rel="sitemap" type="application/xml" title="Sitemap" href="'.route('sitemap.index').'">', false);
    }

    public function test_robots_txt_includes_sitemap_and_disallow_rules(): void
    {
        $response = $this->get('/robots.txt');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        $response->assertSee('Disallow: /admin');
        $response->assertSee('Disallow: /checkout');
        $response->assertSee('Sitemap: '.route('sitemap.index'));
    }

    public function test_artisan_sitemap_refresh_command_succeeds(): void
    {
        $this->artisan('sitemap:refresh')->assertSuccessful();
    }

    /**
     * @return list<string>
     */
    private function extractLocs(string $xmlContent, string $element): array
    {
        $xml = new SimpleXMLElement($xmlContent);
        $locs = [];

        foreach ($xml->{$element} as $node) {
            $locs[] = (string) $node->loc;
        }

        return $locs;
    }
}
