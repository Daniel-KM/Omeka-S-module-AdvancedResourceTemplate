<?php declare(strict_types=1);

namespace AdvancedResourceTemplateTest\Job;

use AdvancedResourceTemplate\Job\FetchUriFavicons;
use PHPUnit\Framework\TestCase;

/**
 * Extraction of the icons declared in the home page of a domain.
 */
class FetchUriFaviconsTest extends TestCase
{
    public function testSmallIconsAreFirstAndSvgAndMaskIconsAreSkipped(): void
    {
        $html = <<<'HTML'
            <html><head>
            <link rel="apple-touch-icon" href="/apple.png">
            <link rel="mask-icon" href="/mask.png">
            <link rel="icon" type="image/svg+xml" href="/icon.svg">
            <link rel="icon" sizes="16x16" href="icon-16.png">
            <link rel="shortcut icon" href="//cdn.example.org/favicon.ico">
            <link rel="icon" sizes="32x32" href="https://static.example.org/icon-32.png">
            <link rel="stylesheet" href="/style.css">
            </head><body></body></html>
            HTML;
        $this->assertSame([
            'https://static.example.org/icon-32.png',
            'https://example.org/dir/icon-16.png',
            'https://cdn.example.org/favicon.ico',
            'https://example.org/apple.png',
        ], FetchUriFavicons::extractIconUrls($html, 'https://example.org/dir/page.html'));
    }

    public function testEmptyPageHasNoIcon(): void
    {
        $this->assertSame([], FetchUriFavicons::extractIconUrls('', 'https://example.org/'));
    }

    public function testResolveUrl(): void
    {
        $this->assertSame('https://example.org/favicon.ico', FetchUriFavicons::resolveUrl('/favicon.ico', 'https://example.org/a/b'));
        $this->assertSame('http://example.org:8080/a/x.png', FetchUriFavicons::resolveUrl('x.png', 'http://example.org:8080/a/b'));
        $this->assertSame('https://other.org/x.png', FetchUriFavicons::resolveUrl('//other.org/x.png', 'https://example.org/'));
    }
}
