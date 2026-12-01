<?php

declare(strict_types=1);

namespace RssMan;

/**
 * Saved filters: the parameters of /filter-rss under a slug name, all stored in one
 * JSON file {"<slug>": {...}, ...} and served as filtered feeds under /f/<slug>.
 *
 * Filters are associative arrays with the keys url, filter, exclude (null if not
 * set), fields and case_sensitive.
 */
final class Filters
{
    public const SLUG_PATTERN = '^[A-Za-z0-9-]{1,64}$';
    private const MAX_URL_LENGTH = 2000;

    public function __construct(private readonly string $path)
    {
    }

    public static function isValidSlug(string $slug): bool
    {
        return preg_match('/' . self::SLUG_PATTERN . '/D', $slug) === 1;
    }

    /** @param list<string|int> $loc */
    public static function slugError(array $loc): array
    {
        return fieldError('string_pattern_mismatch', $loc, "String should match pattern '" . self::SLUG_PATTERN . "'");
    }

    /** @return list<array<string, mixed>> filters with their slug, sorted by slug */
    public function list(): array
    {
        $filters = [];
        foreach ($this->read() as $slug => $filter) {
            $filters[] = self::filter((string) $slug, $filter);
        }
        usort($filters, static fn (array $a, array $b): int => strcmp(strtolower($a['slug']), strtolower($b['slug'])));
        return $filters;
    }

    public function get(string $slug): array
    {
        $filters = $this->read();
        if (!array_key_exists($slug, $filters)) {
            throw new HttpError(404, "Filter '$slug' not found");
        }
        return self::filter($slug, $filters[$slug]);
    }

    /** @param mixed $body decoded JSON body {"slug": ..., "url": ..., ...} */
    public function create(mixed $body): array
    {
        $errors = [];
        $fields = self::bodyObject($body, $errors);
        if ($fields !== null) {
            $slug = self::validateSlug($fields, $errors, required: true);
            $filter = self::validate($fields, ['body'], $errors);
        }
        if ($errors) {
            throw validationError($errors);
        }

        $this->locked(function () use ($slug, $filter): void {
            $filters = $this->read();
            if (array_key_exists($slug, $filters)) {
                throw new HttpError(409, "Filter '$slug' already exists");
            }
            $filters[$slug] = $filter;
            $this->write($filters);
        });
        return self::filter($slug, $filter);
    }

    /**
     * Change the given settings; a "slug" in the body renames the filter.
     *
     * @param mixed $body decoded JSON body with the settings to change
     */
    public function update(string $slug, mixed $body): array
    {
        $errors = [];
        $fields = self::bodyObject($body, $errors);
        $newSlug = $fields === null ? null : self::validateSlug($fields, $errors, required: false);
        if ($errors) {
            throw validationError($errors);
        }

        return $this->locked(function () use ($slug, $fields, $newSlug): array {
            $filters = $this->read();
            if (!array_key_exists($slug, $filters)) {
                throw new HttpError(404, "Filter '$slug' not found");
            }
            $errors = [];
            $filter = self::validate(array_replace($filters[$slug], $fields), ['body'], $errors);
            if ($errors) {
                throw validationError($errors);
            }
            $newSlug ??= $slug;
            if ($newSlug !== $slug && array_key_exists($newSlug, $filters)) {
                throw new HttpError(409, "Filter '$newSlug' already exists");
            }

            // Rebuild the array to keep the position of a renamed filter in the file.
            $updated = [];
            foreach ($filters as $key => $value) {
                $key = (string) $key;
                if ($key === $slug) {
                    $updated[$newSlug] = $filter;
                } else {
                    $updated[$key] = $value;
                }
            }
            $this->write($updated);
            return self::filter($newSlug, $filter);
        });
    }

    public function delete(string $slug): void
    {
        $this->locked(function () use ($slug): void {
            $filters = $this->read();
            if (!array_key_exists($slug, $filters)) {
                throw new HttpError(404, "Filter '$slug' not found");
            }
            unset($filters[$slug]);
            $this->write($filters);
        });
    }

    /** @return array<string, array<string, mixed>> slug => filter (numeric slugs become int keys) */
    private function read(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $errors = [];
        $filters = [];
        try {
            $data = json_decode(file_get_contents($this->path), false, 512, JSON_THROW_ON_ERROR);
            if ($data !== []) {
                if (!$data instanceof \stdClass) {
                    $errors[] = fieldError('dict_type', [], 'Input should be a valid dictionary');
                    $data = new \stdClass();
                }
                foreach (get_object_vars($data) as $slug => $fields) {
                    $slug = (string) $slug;
                    if (!self::isValidSlug($slug)) {
                        $errors[] = self::slugError([$slug]);
                    } elseif (($fieldValues = self::bodyObject($fields, $errors, [$slug])) !== null) {
                        $filter = self::validate($fieldValues, [$slug], $errors);
                        if ($filter !== null) {
                            $filters[$slug] = $filter;
                        }
                    }
                }
            }
        } catch (\JsonException $error) {
            $errors[] = fieldError('json_invalid', [], $error->getMessage());
        }
        if ($errors) {
            $first = $errors[0];
            $location = $first['loc'] ? implode('.', $first['loc']) . ': ' : '';
            throw new HttpError(500, 'Filter file ' . basename($this->path) . " is invalid: $location{$first['msg']}");
        }
        return $filters;
    }

    /** Write atomically, so a crash never leaves a half-written filter file. */
    private function write(array $filters): void
    {
        $temporaryPath = "$this->path.tmp";
        file_put_contents(
            $temporaryPath,
            // Cast to an object, so no filters or only numeric slugs still give a JSON object.
            json_encode((object) $filters, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
        );
        rename($temporaryPath, $this->path);
    }

    /**
     * Serialize all read-modify-write operations on the filter file, also across processes.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function locked(callable $operation): mixed
    {
        $lock = fopen("$this->path.lock", 'c');
        flock($lock, LOCK_EX);
        try {
            return $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function filter(string $slug, array $filter): array
    {
        return ['slug' => $slug, ...$filter];
    }

    /**
     * @param list<string|int> $loc
     * @return array<string, mixed>|null the fields of a JSON object
     */
    private static function bodyObject(mixed $body, array &$errors, array $loc = ['body']): ?array
    {
        if (!$body instanceof \stdClass) {
            $errors[] = fieldError('model_attributes_type', $loc, 'Input should be a valid dictionary or object to extract fields from');
            return null;
        }
        return get_object_vars($body);
    }

    private static function validateSlug(array $fields, array &$errors, bool $required): ?string
    {
        $slug = $fields['slug'] ?? null;
        if ($slug === null) {
            if ($required) {
                $errors[] = fieldError('missing', ['body', 'slug'], 'Field required');
            }
            return null;
        }
        if (!is_string($slug)) {
            $errors[] = fieldError('string_type', ['body', 'slug'], 'Input should be a valid string');
            return null;
        }
        if (!self::isValidSlug($slug)) {
            $errors[] = self::slugError(['body', 'slug']);
            return null;
        }
        return $slug;
    }

    /**
     * Validate the settings of a filter the same way /filter-rss does; unknown keys are ignored.
     *
     * @param list<string|int> $loc
     * @return array<string, mixed>|null
     */
    private static function validate(array $fields, array $loc, array &$errors): ?array
    {
        $errorCount = count($errors);
        $caseSensitive = $fields['case_sensitive'] ?? false;
        if (!is_bool($caseSensitive)) {
            $errors[] = fieldError('bool_type', [...$loc, 'case_sensitive'], 'Input should be a valid boolean');
            $caseSensitive = false;
        }
        $filter = [
            'url' => self::validateUrl($fields, [...$loc, 'url'], $errors),
            'filter' => self::validatePattern($fields['filter'] ?? null, $caseSensitive, [...$loc, 'filter'], $errors),
            'exclude' => self::validatePattern($fields['exclude'] ?? null, $caseSensitive, [...$loc, 'exclude'], $errors),
            'fields' => self::validateFields($fields['fields'] ?? null, [...$loc, 'fields'], $errors),
            'case_sensitive' => $caseSensitive,
        ];
        return count($errors) === $errorCount ? $filter : null;
    }

    private static function validateUrl(array $fields, array $loc, array &$errors): ?string
    {
        if (!array_key_exists('url', $fields)) {
            $errors[] = fieldError('missing', $loc, 'Field required');
            return null;
        }
        $url = $fields['url'];
        if (!is_string($url)) {
            $errors[] = fieldError('string_type', $loc, 'Input should be a valid string');
            return null;
        }
        $url = preg_replace('/^\s+|\s+$/u', '', $url);
        if (charLength($url) > self::MAX_URL_LENGTH) {
            $errors[] = fieldError('string_too_long', $loc, 'String should have at most ' . self::MAX_URL_LENGTH . ' characters');
            return null;
        }
        if (!isHttpUrl($url) && preg_match(App::YOUTUBE_CHANNEL_ID, $url) !== 1) {
            $errors[] = fieldError('value_error', $loc, 'Value error, must be an absolute http or https URL or a YouTube channel ID (UC...)');
            return null;
        }
        return $url;
    }

    /** @return ?string null if not set (or invalid) */
    private static function validatePattern(mixed $pattern, bool $caseSensitive, array $loc, array &$errors): ?string
    {
        if ($pattern === null || $pattern === '') {
            return null;
        }
        if (!is_string($pattern)) {
            $errors[] = fieldError('string_type', $loc, 'Input should be a valid string');
            return null;
        }
        if (charLength($pattern) > App::MAX_PATTERN_LENGTH) {
            $errors[] = fieldError('string_too_long', $loc, 'String should have at most ' . App::MAX_PATTERN_LENGTH . ' characters');
            return null;
        }
        try {
            Feed::compilePattern($pattern, $caseSensitive);
        } catch (RegexError $error) {
            $errors[] = fieldError('value_error', $loc, "Value error, invalid regular expression: {$error->getMessage()}");
            return null;
        }
        return $pattern;
    }

    /** @return list<string> see Feed::FIELDS, ["title"] if not set */
    private static function validateFields(mixed $values, array $loc, array &$errors): array
    {
        if ($values === null) {
            return ['title'];
        }
        if (!is_array($values)) {
            $errors[] = fieldError('list_type', $loc, 'Input should be a valid list');
            return [];
        }
        $valid = true;
        foreach ($values as $index => $value) {
            if (!is_string($value) || !in_array($value, Feed::FIELDS, true)) {
                $errors[] = fieldError('literal_error', [...$loc, $index], "Input should be 'title' or 'description'");
                $valid = false;
            }
        }
        if (!$valid) {
            return [];
        }
        return array_values(array_unique($values)) ?: ['title'];
    }
}
