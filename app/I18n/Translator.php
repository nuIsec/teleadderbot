<?php
declare(strict_types=1);

namespace App\I18n;

/**
 * Handles multi-language translation across English (default), Arabic, Russian, and Chinese.
 */
final class Translator
{
    public const SUPPORTED_LANGUAGES = ['en', 'ar', 'ru', 'zh'];

    private string $defaultLanguage;
    /** @var array<string, array<string, string>> */
    private array $catalogs = [];
    private string $localesDir;

    public function __construct(string $defaultLanguage = 'en', ?string $localesDir = null)
    {
        $this->defaultLanguage = self::normalizeLanguage($defaultLanguage);
        $this->localesDir = $localesDir ?? __DIR__ . '/locales';
    }

    public static function normalizeLanguage(?string $lang): string
    {
        $code = strtolower(trim((string) $lang));
        if ($code === '') {
            return 'en';
        }
        // Support Telegram language_code prefixes such as 'ar-EG', 'zh-hans', 'ru-RU'
        $base = explode('-', explode('_', $code)[0])[0];
        return in_array($base, self::SUPPORTED_LANGUAGES, true) ? $base : 'en';
    }

    public function getDefaultLanguage(): string
    {
        return $this->defaultLanguage;
    }

    public function getLanguageName(string $lang): string
    {
        return match (self::normalizeLanguage($lang)) {
            'ar' => 'العربية',
            'ru' => 'Русский',
            'zh' => '中文',
            default => 'English',
        };
    }

    /**
     * @param array<string, string|int|float> $params
     */
    public function t(string $lang, string $key, array $params = []): string
    {
        $normalized = self::normalizeLanguage($lang);
        $catalog = $this->loadCatalog($normalized);
        $template = $catalog[$key] ?? null;

        if ($template === null && $normalized !== 'en') {
            $fallback = $this->loadCatalog('en');
            $template = $fallback[$key] ?? $key;
        } elseif ($template === null) {
            $template = $key;
        }

        if ($params === []) {
            return $template;
        }

        $replace = [];
        foreach ($params as $pKey => $pVal) {
            $replace['{' . $pKey . '}'] = (string) $pVal;
        }
        return strtr($template, $replace);
    }

    /**
     * @return array<string, string>
     */
    private function loadCatalog(string $lang): array
    {
        if (isset($this->catalogs[$lang])) {
            return $this->catalogs[$lang];
        }

        $file = rtrim($this->localesDir, '/\\') . DIRECTORY_SEPARATOR . $lang . '.php';
        if (!is_file($file)) {
            $this->catalogs[$lang] = [];
            return [];
        }

        /** @var mixed $loaded */
        $loaded = require $file;
        $this->catalogs[$lang] = is_array($loaded) ? $loaded : [];
        return $this->catalogs[$lang];
    }
}
