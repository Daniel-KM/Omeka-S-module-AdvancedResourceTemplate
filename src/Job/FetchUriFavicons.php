<?php declare(strict_types=1);

namespace AdvancedResourceTemplate\Job;

use AdvancedResourceTemplate\Stdlib\UriSources;
use Omeka\Job\AbstractJob;

/**
 * Fetch the favicon of each domain of the uri values.
 *
 * The favicons are stored in the directory "favicons" of the file store, so the
 * visitors never request the external sites. The domains with an icon set in
 * the config are skipped.
 */
class FetchUriFavicons extends AbstractJob
{
    /**
     * Max size of a favicon in bytes.
     */
    const MAX_SIZE = 512000;

    /**
     * Allowed media types and their extension. Svg is not allowed, because it
     * may contain scripts when the file is opened directly.
     */
    const MEDIA_TYPES = [
        'image/vnd.microsoft.icon' => 'ico',
        'image/x-icon' => 'ico',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
    ];

    /**
     * @var \Laminas\Http\Client
     */
    protected $httpClient;

    /**
     * @var \Laminas\Log\Logger
     */
    protected $logger;

    public function perform(): void
    {
        $services = $this->getServiceLocator();
        $this->logger = $services->get('Omeka\Logger');
        $this->httpClient = $services->get('Omeka\HttpClient');
        $settings = $services->get('Omeka\Settings');
        $store = $services->get('Omeka\File\Store');
        $uriSources = new UriSources($settings, $store);

        $force = (bool) $this->getArg('force');
        $favicons = $settings->get('advancedresourcetemplate_uri_favicons') ?: [];

        // An icon set as url in the config is downloaded instead of the favicon,
        // and a domain with an icon file is skipped.
        $iconUrls = [];
        $iconFiles = [];
        foreach ($uriSources->configuredSources() as $domain => [, $icon]) {
            if (preg_match('~^https?://~i', $icon)) {
                $iconUrls[$domain] = $icon;
            } elseif ($icon !== '') {
                $iconFiles[$domain] = $icon;
            }
        }
        $domains = array_unique(array_merge(
            array_diff($this->listDomains(), array_keys($iconFiles)),
            array_keys($iconUrls)
        ));
        if (!$force) {
            $domains = array_diff($domains, array_keys($favicons));
        }

        $this->logger->notice(
            'Fetching the favicons of {count} domains.', // @translate
            ['count' => count($domains)]
        );

        $fetched = 0;
        $failed = [];
        $total = count($domains);
        $index = 0;
        foreach ($domains as $domain) {
            if ($this->shouldStop()) {
                break;
            }
            ++$index;
            $favicon = isset($iconUrls[$domain])
                ? $this->download($iconUrls[$domain])
                : $this->fetchFavicon($domain);
            if (!$favicon) {
                $failed[] = $domain;
                $this->logger->info(
                    'Domain {index}/{total} {domain}: no favicon found.', // @translate
                    ['index' => $index, 'total' => $total, 'domain' => $domain]
                );
                continue;
            }
            $this->logger->info(
                'Domain {index}/{total} {domain}: favicon found ({extension}).', // @translate
                ['index' => $index, 'total' => $total, 'domain' => $domain, 'extension' => $favicon['extension']]
            );
            $filename = $domain . '.' . $favicon['extension'];
            $tempPath = tempnam(sys_get_temp_dir(), 'favicon');
            file_put_contents($tempPath, $favicon['content']);
            $previous = $favicons[$domain] ?? null;
            if ($previous && $previous !== $filename) {
                $store->delete(UriSources::STORAGE_DIR . '/' . $previous);
            }
            $store->put($tempPath, UriSources::STORAGE_DIR . '/' . $filename);
            @unlink($tempPath);
            $favicons[$domain] = $filename;
            ++$fetched;
        }

        ksort($favicons);
        $settings->set('advancedresourcetemplate_uri_favicons', $favicons);

        // The domains without favicon are listed in the config of the module.
        $missing = array_merge($settings->get('advancedresourcetemplate_uri_favicons_missing') ?: [], $failed);
        $missing = array_values(array_unique(array_diff($missing, array_keys($favicons))));
        sort($missing);
        $settings->set('advancedresourcetemplate_uri_favicons_missing', $missing);

        $this->logger->notice(
            '{count} favicons fetched.', // @translate
            ['count' => $fetched]
        );
        if ($failed) {
            $this->logger->warn(
                'No favicon found for {count} domains: {domains}. Set their icon in the config of the module if needed.', // @translate
                ['count' => count($failed), 'domains' => implode(', ', $failed)]
            );
        }
    }

    /**
     * List the domains of the uri values.
     */
    protected function listDomains(): array
    {
        $connection = $this->getServiceLocator()->get('Omeka\Connection');
        $hosts = $connection->executeQuery(
            <<<'SQL'
            SELECT DISTINCT LOWER(SUBSTRING_INDEX(SUBSTRING_INDEX(`uri`, '/', 3), '/', -1))
            FROM `value`
            WHERE `uri` LIKE 'http%'
            SQL
        )->fetchFirstColumn();
        $domains = [];
        foreach ($hosts as $host) {
            $domain = UriSources::host('https://' . $host);
            if (strpos($domain, '.') !== false) {
                $domains[$domain] = $domain;
            }
        }
        sort($domains);
        return array_values($domains);
    }

    /**
     * Fetch the favicon of a domain, declared in its home page or the default
     * one.
     *
     * @return array|null Keys "content" and "extension".
     */
    protected function fetchFavicon(string $domain): ?array
    {
        foreach (['https://' . $domain . '/', 'https://www.' . $domain . '/', 'http://' . $domain . '/'] as $homeUrl) {
            $response = $this->request($homeUrl);
            if (!$response) {
                continue;
            }
            $baseUrl = $this->httpClient->getUri()->toString() ?: $homeUrl;
            $urls = static::extractIconUrls((string) $response->getBody(), $baseUrl);
            $urls[] = static::resolveUrl('/favicon.ico', $baseUrl);
            foreach (array_unique($urls) as $url) {
                $favicon = $this->download($url);
                if ($favicon) {
                    return $favicon;
                }
            }
            return null;
        }
        return null;
    }

    /**
     * @return \Laminas\Http\Response|null
     */
    protected function request(string $url)
    {
        try {
            $this->httpClient
                ->reset()
                ->setUri($url)
                ->setOptions(['timeout' => 10, 'maxredirects' => 5])
                ->setHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Omeka S)']);
            $response = $this->httpClient->send();
        } catch (\Throwable $e) {
            return null;
        }
        return $response->isSuccess() ? $response : null;
    }

    protected function download(string $url): ?array
    {
        $response = $this->request($url);
        if (!$response) {
            return null;
        }
        $content = (string) $response->getBody();
        $size = strlen($content);
        if (!$size || $size > self::MAX_SIZE) {
            return null;
        }
        $mediaType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);
        $extension = self::MEDIA_TYPES[$mediaType] ?? null;
        return $extension
            ? ['content' => $content, 'extension' => $extension]
            : null;
    }

    /**
     * Extract the urls of the icons declared in a html page, best ones first.
     *
     * The small icons are preferred to the big touch icons.
     */
    public static function extractIconUrls(string $html, string $baseUrl): array
    {
        if (trim($html) === '') {
            return [];
        }

        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $icons = [];
        foreach ((new \DOMXPath($doc))->query('//link[@rel][@href]') as $index => $link) {
            /** @var \DOMElement $link */
            $rels = preg_split('~\s+~', strtolower(trim($link->getAttribute('rel'))));
            $href = trim($link->getAttribute('href'));
            if ($href === ''
                || in_array('mask-icon', $rels)
                || (!in_array('icon', $rels) && !in_array('apple-touch-icon', $rels))
                || strtolower($link->getAttribute('type')) === 'image/svg+xml'
                || preg_match('~\.svg(\?|$)~i', $href)
            ) {
                continue;
            }
            $sizes = strtolower($link->getAttribute('sizes'));
            $score = in_array('icon', $rels)
                ? (strpos($sizes, '32x32') !== false ? 0 : (strpos($sizes, '16x16') !== false ? 1 : 2))
                : 3;
            $icons[] = [$score, $index, static::resolveUrl($href, $baseUrl)];
        }

        sort($icons);
        return array_values(array_unique(array_column($icons, 2)));
    }

    /**
     * Resolve a link relative to a base url.
     */
    public static function resolveUrl(string $href, string $baseUrl): string
    {
        if (preg_match('~^https?://~i', $href)) {
            return $href;
        }
        $base = parse_url($baseUrl);
        $scheme = $base['scheme'] ?? 'https';
        $origin = $scheme . '://' . ($base['host'] ?? '') . (isset($base['port']) ? ':' . $base['port'] : '');
        if (strpos($href, '//') === 0) {
            return $scheme . ':' . $href;
        }
        if (strpos($href, '/') === 0) {
            return $origin . $href;
        }
        $path = $base['path'] ?? '/';
        $dir = substr($path, 0, (int) strrpos($path, '/') + 1);
        return $origin . ($dir ?: '/') . $href;
    }
}
