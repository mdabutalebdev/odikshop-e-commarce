<?php

use App\Services\SitemapService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('sitemap:refresh', function (SitemapService $sitemaps) {
    SitemapService::clearCache();
    $sitemaps->indexXml();
    $sitemaps->pagesXml();
    $sitemaps->categoriesXml();

    $pages = $sitemaps->productPageCount();
    for ($page = 1; $page <= $pages; $page++) {
        $sitemaps->productsXml($page);
    }

    $stats = $sitemaps->stats();
    $this->info("Sitemap cache refreshed ({$stats['pages']} pages, {$stats['categories']} categories, {$stats['products']} products across {$pages} product sitemap(s)).");
})->purpose('Clear and warm up the XML sitemap cache');
