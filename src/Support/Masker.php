<?php

namespace Afsunday\HttpLens\Support;

use Illuminate\Support\Str;

class Masker
{
    public const FAILED = 'Not saved: the sensitive values could not be hidden.';

    /** @var array<int, string> */
    protected array $fields;

    /** @var array<string, string> */
    protected array $patterns;

    /**
     * @param  array<int, string>  $fields
     */
    public function __construct(array $fields, protected string $mask)
    {
        $fields = array_map(fn ($field) => strtolower(trim((string) $field)), $fields);

        $this->fields = array_values(array_unique(array_filter($fields, fn ($field) => $field !== '')));
        $this->patterns = $this->fields === [] ? [] : $this->patterns();
    }

    /**
     * Hide sensitive values in an array or text, then apply the size limits.
     */
    public function mask(mixed $data): mixed
    {
        if (is_array($data)) {
            return $this->maskArray($data);
        }

        if (! is_string($data)) {
            return $data;
        }

        $maxLength = (int) config('httplens.field_max_length', 10000);
        $text = $this->maskText($data);

        return $maxLength > 0 ? Str::limit($text, $maxLength) : $text;
    }

    /**
     * Hide sensitive values in XML, JSON, form data or plain text.
     */
    public function maskText(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');

        if ($this->patterns === [] || strpbrk($text, '<&=:') === false) {
            return $text;
        }

        return preg_replace(array_keys($this->patterns), array_values($this->patterns), $text) ?? self::FAILED;
    }

    /**
     * Hide the sensitive fields of an array, at every level.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    protected function maskArray(array $data): array
    {
        $maxRows = (int) config('httplens.field_max_rows', 10000);

        if ($maxRows > 0 && count($data) > $maxRows) {
            $data = array_slice($data, 0, $maxRows, true);
            $data['_httplens_truncated'] = true;
        }

        foreach ($data as $key => $value) {
            if (! in_array(strtolower((string) $key), $this->fields, true)) {
                $data[$key] = $this->mask($value);
            } elseif (is_array($value)) {
                $data[$key] = array_fill_keys(array_keys($value), $this->mask);
            } else {
                $data[$key] = $this->mask;
            }
        }

        return $data;
    }

    /**
     * The patterns that find sensitive values in text, with their replacements.
     *
     * @return array<string, string>
     */
    protected function patterns(): array
    {
        $names = implode('|', array_map(fn ($field) => preg_quote($field, '~'), $this->fields));
        $mask = addcslashes($this->mask, '\\$');

        $open = '(?:<|&(?:amp;)*lt;)';
        $close = '(?:>|&(?:amp;)*gt;)';

        // <password>value</password>, with any prefix, including XML sent as text inside XML.
        $patterns = [
            '~(' . $open . ')((?:[\w.-]+:)?(?:' . $names . '))(?:\s(?:(?!' . $close . ')[^<])*)?(?<!/)(' . $close . ')'
                . '.*?(?:' . $open . '/\2\s*' . $close . '|\z)~is' => '${1}${2}${3}' . $mask . '${1}/${2}${3}',
        ];

        // password=value, where & ends the value, then password: value and password => value.
        foreach (['=(?!>)' => '&', '(?:=>|:)' => ''] as $separator => $end) {
            $value = '(?|(\\\\+["\']).*?(?:\3|\z)'
                . '|(")(?:[^"\\\\]++|\\\\.)*+"?'
                . '|(\')(?:[^\'\\\\]++|\\\\.)*+\'?'
                . '|()(?:(?:bearer|basic)\s+)?[^\s"\'<>' . $end . ']+)';

            $patterns['~(?:(?<![\w-])|(?<=%5B))(' . $names . ')((?:\]|%5D)*\\\\*["\']?\s*' . $separator . '\s*)' . $value . '~is']
                = '${1}${2}${3}' . $mask . '${3}';
        }

        return $patterns;
    }
}
