<?php declare(strict_types=1);

namespace AdvancedResourceTemplate\Stdlib;

use Omeka\File\Store\StoreInterface;
use Omeka\Settings\Settings;

/**
 * Name and icon of the source of an external uri, from its domain.
 *
 * The icons are the favicons fetched by the job FetchUriFavicons. The sources
 * set in the config of the module replace their name or their icon.
 */
class UriSources
{
    /**
     * Directory of the favicons in the file store.
     */
    const STORAGE_DIR = 'favicons';

    /**
     * @var \Omeka\Settings\Settings
     */
    protected $settings;

    /**
     * @var \Omeka\File\Store\StoreInterface
     */
    protected $store;

    /**
     * @var array|null
     */
    protected $sources;

    public function __construct(Settings $settings, StoreInterface $store)
    {
        $this->settings = $settings;
        $this->store = $store;
    }

    /**
     * Get the source of an uri, checking its host, then its parent domains.
     *
     * @return array|null Keys "domain", "name", "icon" (url, may be empty) and
     * "slug" (for css classes).
     */
    public function get(string $uri): ?array
    {
        $domain = static::host($uri);
        $sources = $this->sources();
        while (strpos($domain, '.') !== false) {
            if (isset($sources[$domain])) {
                return $sources[$domain];
            }
            $domain = substr($domain, strpos($domain, '.') + 1);
        }
        return null;
    }

    /**
     * Get the host of an uri, lower case and without "www.".
     */
    public static function host(string $uri): string
    {
        $host = strtolower((string) parse_url(trim($uri), PHP_URL_HOST));
        return strpos($host, 'www.') === 0 ? substr($host, 4) : $host;
    }

    /**
     * Get all sources by domain, merging the favicons and the config.
     */
    public function sources(): array
    {
        if ($this->sources !== null) {
            return $this->sources;
        }

        $this->sources = [];

        foreach ($this->settings->get('advancedresourcetemplate_uri_favicons') ?: [] as $domain => $filename) {
            $domain = (string) $domain;
            $this->sources[$domain] = $this->source(
                $domain,
                $domain,
                $this->store->getUri(self::STORAGE_DIR . '/' . $filename)
            );
        }

        foreach ($this->configuredSources() as $domain => $nameAndIcon) {
            $domain = (string) $domain;
            [$name, $icon] = $nameAndIcon;
            $current = $this->sources[$domain] ?? null;
            if (preg_match('~^https?://~i', $icon) && isset($current['icon'])) {
                // The icon set as url is downloaded by the job.
                $icon = $current['icon'];
            } elseif ($icon !== '' && strpbrk($icon, '/:') === false) {
                $icon = $this->store->getUri(self::STORAGE_DIR . '/' . $icon);
            }
            $this->sources[$domain] = $this->source(
                $domain,
                $name !== '' ? $name : ($current['name'] ?? $domain),
                $icon !== '' ? $icon : ($current['icon'] ?? '')
            );
        }

        return $this->sources;
    }

    /**
     * Get the sources set in the config: domain => [name, icon].
     *
     * The setting is a list of lines "domain = name | icon", where the icon is
     * a file of the directory "favicons" of the file store or an url.
     */
    public function configuredSources(): array
    {
        $setting = $this->settings->get('advancedresourcetemplate_uri_sources') ?: [];
        $lines = is_string($setting) ? preg_split('~\R~', $setting) : $setting;
        $list = [];
        foreach ($lines as $key => $line) {
            // A list of lines "domain = value" or an array domain => value.
            if (is_int($key) && strpos((string) $line, '=') !== false) {
                [$key, $line] = explode('=', (string) $line, 2);
            }
            $list[trim((string) $key)] = trim((string) $line);
        }

        $result = [];
        foreach ($list as $domain => $value) {
            $domain = static::host('https://' . trim((string) $domain));
            if ($domain === '') {
                continue;
            }
            [$name, $icon] = array_map('trim', explode('|', (string) $value, 2) + [1 => '']);
            $result[$domain] = [$name, $icon];
        }
        return $result;
    }

    protected function source(string $domain, string $name, string $icon): array
    {
        return [
            'domain' => $domain,
            'name' => $name,
            'icon' => $icon,
            'slug' => trim((string) preg_replace('~[^a-z0-9]+~', '-', strtolower($name)), '-'),
        ];
    }
}
