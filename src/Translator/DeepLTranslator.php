<?php

namespace S2Hub\AutoTranslate\Translator;

use Exception;
use RuntimeException;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;
use \DeepL\DeepLClient;

class DeepLTranslator implements Translatable
{
    use Extensible;
    use Configurable;
    use Injectable;
    use APITranslator;

    private DeepLClient $client;

    private static $sourceLocales = null;
    private static $targetLocales = null;
    private static $glossaries = [];

    public function __construct(string|null $apiKey = null)
    {
        if ($apiKey === null) {
            $apiKey = $this->getAPIKey("DEEPL_API_KEY");
        }

        $this->client = new DeepLClient($apiKey);

        if (self::$sourceLocales === null) {
            self::$sourceLocales = static::config()->get("source_locales");
        }

        if (self::$targetLocales === null) {
            self::$targetLocales = static::config()->get("target_locales");
        }

        if (self::$glossaries === []) {
            self::$glossaries = static::config()->get("glossaries");
        }
    }

    /**
     * Maximum payload size per DeepL API request in bytes.
     * DeepL rejects requests larger than 75kB; we use 70kB to stay safely below.
     */
    private static int $max_chunk_bytes = 70000;

    /**
     * Maximum number of texts DeepL accepts in a single batched translateText() call.
     */
    private static int $max_texts_per_batch = 50;

    /**
     * Whether the DeepL usage/quota has already been checked in this process.
     * Checking it on every translate() call was costing one extra HTTP request
     * per object per locale; once per process is enough to catch an exhausted quota.
     */
    private static bool $usageChecked = false;

    #[\Override]
    public function translate(string $text, string $sourceLocale, string $targetLocale): string
    {
        try {
            if (!self::$usageChecked) {
                $usage = $this->client->getUsage();
                // deepl/deepl-php 2.x renamed anyLimitReached() to anyCharacterLimitReached()
                $limitReached = method_exists($usage, 'anyCharacterLimitReached')
                    ? $usage->anyCharacterLimitReached()
                    : $usage->anyLimitReached();
                if ($limitReached) {
                    throw new RuntimeException('Translation failed: DeepL API character limit reached');
                }
                self::$usageChecked = true;
            }

            $json = json_decode($text, true);

            // Group string fields by their option signature first — DeepL requires every
            // text in a single batched request to share the same source/target lang and
            // options (tag_handling, glossary, ...) — then translate each group with as
            // few API calls as possible instead of one call per field.
            $groups = [];
            foreach ($json as $key => $value) {
                if (!is_string($value)) {
                    continue;
                }

                $isHtml = $this->looksLikeHtml($value);

                $options = [];
                if ($isHtml) {
                    $options['tag_handling'] = 'html';
                    $options['tag_handling_version'] = 'v2';
                }
                if (self::$glossaries && array_key_exists(self::$targetLocales[$targetLocale], self::$glossaries)) {
                    $options['glossary'] = self::$glossaries[self::$targetLocales[$targetLocale]];
                }

                $signature = json_encode($options);
                $groups[$signature]['options'] ??= $options;
                $groups[$signature]['isHtml'] ??= $isHtml;
                $groups[$signature]['fields'][$key] = $value;
            }

            foreach ($groups as $group) {
                $translations = $this->translateGroup(
                    $group['fields'],
                    self::$sourceLocales[$sourceLocale],
                    self::$targetLocales[$targetLocale],
                    $group['options'],
                );

                foreach ($translations as $key => $translated) {
                    // When the value is plain text, DeepL may return HTML entities (e.g. &amp;, &quot;).
                    // Convert them back to their original characters.
                    if (!$group['isHtml']) {
                        $translated = html_entity_decode($translated, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }
                    $json[$key] = $translated;
                }
            }

            return json_encode($json);
        } catch (Exception $exception) {
            throw new RuntimeException('Translation failed: ' . $exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    /**
     * Translates a group of fields that all share the same DeepL options, batching them
     * into as few translateText() calls as possible (DeepL accepts an array of texts per
     * request, capped at $max_texts_per_batch and a combined size of $max_chunk_bytes).
     * Individual values that exceed $max_chunk_bytes on their own are translated separately
     * via translateString(), which splits and re-joins them.
     *
     * @param array<string,string> $fields Map of field key => text value
     * @return array<string,string> Map of field key => translated text
     */
    private function translateGroup(array $fields, string $sourceLang, string $targetLang, array $options): array
    {
        $result = [];
        $batchKeys = [];
        $batchTexts = [];
        $batchBytes = 0;

        $flush = function () use (&$batchKeys, &$batchTexts, &$batchBytes, &$result, $sourceLang, $targetLang, $options) {
            if ($batchTexts === []) {
                return;
            }
            $translations = $this->client->translateText($batchTexts, $sourceLang, $targetLang, $options);
            foreach ($batchKeys as $i => $key) {
                $result[$key] = $translations[$i]->text;
            }
            $batchKeys = [];
            $batchTexts = [];
            $batchBytes = 0;
        };

        foreach ($fields as $key => $value) {
            if (strlen($value) > self::$max_chunk_bytes) {
                $flush();
                $result[$key] = $this->translateString($value, $sourceLang, $targetLang, $options);
                continue;
            }

            if (count($batchTexts) >= self::$max_texts_per_batch
                || $batchBytes + strlen($value) > self::$max_chunk_bytes
            ) {
                $flush();
            }

            $batchKeys[] = $key;
            $batchTexts[] = $value;
            $batchBytes += strlen($value);
        }

        $flush();

        return $result;
    }

    /**
     * Returns true if the string appears to contain HTML markup.
     * A simple heuristic: the string contains at least one HTML tag.
     */
    private function looksLikeHtml(string $value): bool
    {
        return (bool) preg_match('/<[a-z][a-z0-9]*[\s\/>]/i', $value);
    }

    /**
     * Translates a single string, splitting it into chunks if it exceeds the
     * maximum payload size to avoid 413 Payload Too Large errors from the DeepL API.
     */
    private function translateString(string $value, string $sourceLang, string $targetLang, array $options): string
    {
        if (strlen($value) <= self::$max_chunk_bytes) {
            return $this->client->translateText($value, $sourceLang, $targetLang, $options)->text;
        }

        $chunks = $this->splitHtmlIntoChunks($value, self::$max_chunk_bytes);
        $translated = '';
        foreach ($chunks as $chunk) {
            $translated .= $this->client->translateText($chunk, $sourceLang, $targetLang, $options)->text;
        }

        return $translated;
    }

    /**
     * Splits an HTML string into chunks no larger than $maxBytes, always
     * breaking after a closing block-level tag so that no HTML is split mid-tag.
     *
     * @return string[]
     */
    private function splitHtmlIntoChunks(string $html, int $maxBytes): array
    {
        $blockTags = 'p|div|li|ul|ol|h[1-6]|table|tr|td|th|thead|tbody|tfoot|'
            . 'section|article|header|footer|blockquote|pre|figure|figcaption';

        preg_match_all(
            '/(<\/(?:' . $blockTags . ')>)/i',
            $html,
            $matches,
            PREG_OFFSET_CAPTURE
        );

        $chunks = [];
        $currentChunk = '';
        $lastPos = 0;

        foreach ($matches[0] as $match) {
            $endPos  = $match[1] + strlen($match[0]);
            $segment = substr($html, $lastPos, $endPos - $lastPos);

            if ($currentChunk !== '' && strlen($currentChunk) + strlen($segment) > $maxBytes) {
                $chunks[]     = $currentChunk;
                $currentChunk = $segment;
            } else {
                $currentChunk .= $segment;
            }

            $lastPos = $endPos;
        }

        // Remaining text after the last block tag (or the entire string if no block tags found)
        if ($lastPos < strlen($html)) {
            $remaining = substr($html, $lastPos);
            if ($currentChunk !== '' && strlen($currentChunk) + strlen($remaining) > $maxBytes) {
                $chunks[]     = $currentChunk;
                $currentChunk = $remaining;
            } else {
                $currentChunk .= $remaining;
            }
        }

        if ($currentChunk !== '') {
            $chunks[] = $currentChunk;
        }

        return $chunks ?: [$html];
    }
}
