<?php

namespace App\Services;

use App\Http\Controllers\PageController;
use App\Models\Category;
use App\Models\Product;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use XMLWriter;

class SitemapService
{
    public const PRODUCTS_PER_SITEMAP = 1000;

    private const CACHE_TTL_SECONDS = 3600;

    private const VERSION_KEY = 'sitemap:version';

    /**
     * Build (and cache) the root sitemap index XML document.
     */
    public function indexXml(): string
    {
        return $this->remember('index', function (): string {
            $writer = $this->startWriter();
            $writer->startElement('sitemapindex');
            $writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');

            $latestCategoryAt = Category::active()->max('updated_at');
            $latestProductAt = Product::active()->max('updated_at');
            $pagesLastMod = $this->maxTimestamp([$latestCategoryAt, $latestProductAt]) ?? now();

            $this->writeSitemapEntry($writer, route('sitemap.pages'), $pagesLastMod);
            $this->writeSitemapEntry($writer, route('sitemap.categories'), $this->maxTimestamp([$latestCategoryAt, $latestProductAt]) ?? now());

            $pageCount = $this->productPageCount();
            for ($page = 1; $page <= $pageCount; $page++) {
                $chunkLastMod = Product::active()
                    ->orderBy('id')
                    ->forPage($page, self::PRODUCTS_PER_SITEMAP)
                    ->get(['updated_at'])
                    ->max('updated_at');

                $this->writeSitemapEntry(
                    $writer,
                    route('sitemap.products.page', ['page' => $page]),
                    $this->asCarbon($chunkLastMod) ?? now()
                );
            }

            $writer->endElement();
            $writer->endDocument();

            return $writer->outputMemory();
        });
    }

    /**
     * Build (and cache) the static & storefront landing pages XML sitemap.
     */
    public function pagesXml(): string
    {
        return $this->remember('pages', function (): string {
            $writer = $this->startWriter();
            $writer->startElement('urlset');
            $writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');

            $latestChange = $this->maxTimestamp([
                Category::active()->max('updated_at'),
                Product::active()->max('updated_at'),
            ]) ?? now();

            $urls = [
                ['loc' => route('home'), 'lastmod' => $latestChange, 'changefreq' => 'daily', 'priority' => '1.0'],
                ['loc' => route('shop'), 'lastmod' => $latestChange, 'changefreq' => 'daily', 'priority' => '0.9'],
                ['loc' => route('shop', ['flash_sale' => 1]), 'lastmod' => $latestChange, 'changefreq' => 'daily', 'priority' => '0.8'],
                ['loc' => route('shop', ['featured' => 1]), 'lastmod' => $latestChange, 'changefreq' => 'daily', 'priority' => '0.8'],
                ['loc' => route('shop', ['best_seller' => 1]), 'lastmod' => $latestChange, 'changefreq' => 'daily', 'priority' => '0.8'],
                ['loc' => route('shop', ['new_arrival' => 1]), 'lastmod' => $latestChange, 'changefreq' => 'daily', 'priority' => '0.8'],
                ['loc' => route('contact'), 'lastmod' => null, 'changefreq' => 'monthly', 'priority' => '0.6'],
                ['loc' => route('track'), 'lastmod' => null, 'changefreq' => 'monthly', 'priority' => '0.5'],
            ];

            foreach (array_keys(PageController::PAGE_TITLES) as $slug) {
                $urls[] = [
                    'loc' => route('page', $slug),
                    'lastmod' => null,
                    'changefreq' => 'monthly',
                    'priority' => '0.5',
                ];
            }

            foreach ($urls as $entry) {
                $this->writeUrlEntry(
                    $writer,
                    $entry['loc'],
                    $entry['lastmod'],
                    $entry['changefreq'],
                    $entry['priority']
                );
            }

            $writer->endElement();
            $writer->endDocument();

            return $writer->outputMemory();
        });
    }

    /**
     * Build (and cache) the active categories XML sitemap with image tags.
     */
    public function categoriesXml(): string
    {
        return $this->remember('categories', function (): string {
            $writer = $this->startWriter();
            $writer->startElement('urlset');
            $writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
            $writer->writeAttribute('xmlns:image', 'http://www.google.com/schemas/sitemap-image/1.1');

            $categories = Category::active()
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            $latestByCategory = Product::active()
                ->whereNotNull('category_id')
                ->selectRaw('category_id, MAX(updated_at) as latest_updated_at')
                ->groupBy('category_id')
                ->pluck('latest_updated_at', 'category_id');

            foreach ($categories as $category) {
                $lastMod = $this->maxTimestamp([
                    $category->updated_at,
                    $latestByCategory[$category->id] ?? null,
                ]);

                $images = [];
                if ($imageUrl = $this->absoluteImageUrl($category->image)) {
                    $images[] = [
                        'loc' => $imageUrl,
                        'title' => $category->name_en ?: $category->name_bn ?: $category->slug,
                    ];
                }

                $this->writeUrlEntry(
                    $writer,
                    route('shop', ['category' => $category->slug]),
                    $lastMod,
                    'weekly',
                    $category->parent_id ? '0.7' : '0.8',
                    $images
                );
            }

            $writer->endElement();
            $writer->endDocument();

            return $writer->outputMemory();
        });
    }

    /**
     * Build (and cache) a paginated active products XML sitemap with image tags.
     */
    public function productsXml(int $page = 1): ?string
    {
        if ($page < 1) {
            return null;
        }

        if ($page > 1 && $page > $this->productPageCount()) {
            return null;
        }

        return $this->remember("products:{$page}", function () use ($page): string {
            $writer = $this->startWriter();
            $writer->startElement('urlset');
            $writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
            $writer->writeAttribute('xmlns:image', 'http://www.google.com/schemas/sitemap-image/1.1');

            $products = Product::active()
                ->with('images')
                ->orderBy('id')
                ->forPage($page, self::PRODUCTS_PER_SITEMAP)
                ->get();

            foreach ($products as $product) {
                $images = collect([$product->getRawOriginal('main_image')])
                    ->merge($product->images->pluck('path'))
                    ->filter()
                    ->unique()
                    ->map(fn ($path) => $this->absoluteImageUrl((string) $path))
                    ->filter()
                    ->unique()
                    ->map(fn ($url) => ['loc' => $url, 'title' => $product->name])
                    ->values()
                    ->all();

                $priority = ($product->is_featured || $product->is_best_seller) ? '0.9' : '0.8';
                $changefreq = ($product->is_flash_sale || $product->stock > 0) ? 'daily' : 'weekly';

                $this->writeUrlEntry(
                    $writer,
                    route('product.show', $product),
                    $product->updated_at,
                    $changefreq,
                    $priority,
                    $images
                );
            }

            $writer->endElement();
            $writer->endDocument();

            return $writer->outputMemory();
        });
    }

    /**
     * Return active counts for CLI reporting.
     */
    public function stats(): array
    {
        return [
            'products' => Product::active()->count(),
            'categories' => Category::active()->count(),
            'pages' => count(PageController::PAGE_TITLES) + 8,
            'product_sitemaps' => $this->productPageCount(),
        ];
    }

    public function productPageCount(): int
    {
        $total = Product::active()->count();

        return max(1, (int) ceil($total / self::PRODUCTS_PER_SITEMAP));
    }

    /**
     * Invalidate all cached sitemap XML documents by bumping the version token.
     */
    public static function clearCache(): void
    {
        $next = ((int) Cache::get(self::VERSION_KEY, 1)) + 1;
        Cache::forever(self::VERSION_KEY, $next);
    }

    private function remember(string $segment, callable $callback): string
    {
        $version = (int) Cache::get(self::VERSION_KEY, 1);
        $hostHash = md5(url('/'));
        $key = "sitemap:v{$version}:{$hostHash}:{$segment}";

        return Cache::remember($key, self::CACHE_TTL_SECONDS, $callback);
    }

    private function startWriter(): XMLWriter
    {
        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->setIndent(true);
        $writer->setIndentString('  ');
        $writer->startDocument('1.0', 'UTF-8');

        return $writer;
    }

    private function writeSitemapEntry(XMLWriter $writer, string $loc, ?CarbonInterface $lastMod): void
    {
        $writer->startElement('sitemap');
        $writer->writeElement('loc', $loc);
        if ($lastMod) {
            $writer->writeElement('lastmod', $lastMod->toAtomString());
        }
        $writer->endElement();
    }

    /**
     * @param  array<int, array{loc: string, title?: string}>  $images
     */
    private function writeUrlEntry(
        XMLWriter $writer,
        string $loc,
        ?CarbonInterface $lastMod,
        string $changefreq,
        string $priority,
        array $images = []
    ): void {
        $writer->startElement('url');
        $writer->writeElement('loc', $loc);

        if ($lastMod) {
            $writer->writeElement('lastmod', $lastMod->toAtomString());
        }

        $writer->writeElement('changefreq', $changefreq);
        $writer->writeElement('priority', $priority);

        foreach ($images as $image) {
            $writer->startElement('image:image');
            $writer->writeElement('image:loc', $image['loc']);
            if (! empty($image['title'])) {
                $writer->writeElement('image:title', $image['title']);
            }
            $writer->endElement();
        }

        $writer->endElement();
    }

    private function absoluteImageUrl(?string $path): ?string
    {
        if (empty($path) || is_video($path)) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        $clean = ltrim($path, '/');
        $storagePath = 'storage/'.$clean;

        if (! file_exists(public_path($storagePath)) && ! Storage::disk('public')->exists($clean)) {
            return null;
        }

        return url('/'.$storagePath);
    }

    private function maxTimestamp(array $values): ?CarbonInterface
    {
        $latest = null;

        foreach ($values as $value) {
            $carbon = $this->asCarbon($value);
            if ($carbon && (! $latest || $carbon->greaterThan($latest))) {
                $latest = $carbon;
            }
        }

        return $latest;
    }

    private function asCarbon(mixed $value): ?CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            return Carbon::parse($value);
        }

        return null;
    }
}

