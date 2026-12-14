<?php

namespace App\Http\Controllers;

use App\Services\SitemapService;
use Illuminate\Http\Response;

class SitemapController extends Controller
{
    public function index(SitemapService $sitemaps): Response
    {
        return $this->xmlResponse($sitemaps->indexXml());
    }

    public function pages(SitemapService $sitemaps): Response
    {
        return $this->xmlResponse($sitemaps->pagesXml());
    }

    public function categories(SitemapService $sitemaps): Response
    {
        return $this->xmlResponse($sitemaps->categoriesXml());
    }

    public function products(SitemapService $sitemaps, int $page = 1): Response
    {
        $xml = $sitemaps->productsXml($page);
        abort_if($xml === null, 404);

        return $this->xmlResponse($xml);
    }

    /**
     * Dynamic robots.txt pointing crawlers to the live XML sitemap index.
     */
    public function robots(): Response
    {
        $content = implode("\n", [
            'User-agent: *',
            'Allow: /',
            'Disallow: /admin',
            'Disallow: /cart',
            'Disallow: /checkout',
            'Disallow: /account',
            'Disallow: /wishlist',
            'Disallow: /login',
            'Disallow: /register',
            'Disallow: /search/suggest',
            'Disallow: /load-more-products',
            '',
            'Sitemap: '.route('sitemap.index'),
            '',
        ]);

        return response($content, 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    private function xmlResponse(string $xml): Response
    {
        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}

