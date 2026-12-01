<?php

declare(strict_types=1);

namespace RssMan;

/**
 * Custom podcast channels, stored as JSON files and served as RSS 2.0 feeds.
 *
 * Items are associative arrays with the keys title, url, image, description and
 * added (ISO 8601 string or null).
 */
final class Channels
{
    /** Channel names are used as file names, so only allow a safe character set. */
    public const NAME_PATTERN = '^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$';
    public const ITUNES_NS = 'http://www.itunes.com/dtds/podcast-1.0.dtd';
    public const ATOM_NS = 'http://www.w3.org/2005/Atom';

    /** File extension => enclosure media type. */
    private const MEDIA_TYPES = [
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'm4b' => 'audio/mp4',
        'aac' => 'audio/aac',
        'ogg' => 'audio/ogg',
        'oga' => 'audio/ogg',
        'opus' => 'audio/opus',
        'flac' => 'audio/flac',
        'wav' => 'audio/x-wav',
        'mp4' => 'video/mp4',
        'm4v' => 'video/mp4',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
        'mkv' => 'video/x-matroska',
        'avi' => 'video/x-msvideo',
    ];

    private readonly \Closure $download;

    /** @param callable(string): string $download used to fetch YouTube video pages */
    public function __construct(private readonly string $directory, callable $download)
    {
        $this->download = \Closure::fromCallable($download);
    }

    public static function isValidName(string $name): bool
    {
        return preg_match('/' . self::NAME_PATTERN . '/D', $name) === 1;
    }

    /** @param list<string|int> $loc */
    public static function nameError(array $loc): array
    {
        return fieldError('string_pattern_mismatch', $loc, "String should match pattern '" . self::NAME_PATTERN . "'");
    }

    /** @return list<array{name: string, item_count: int}> */
    public function list(): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }
        $names = [];
        foreach (scandir($this->directory) as $file) {
            if (str_ends_with($file, '.json') && strlen($file) > 5 && is_file("$this->directory/$file")) {
                $names[] = substr($file, 0, -5);
            }
        }
        usort($names, static fn (string $a, string $b): int => strcmp(strtolower($a), strtolower($b)));
        return array_map(
            fn (string $name): array => ['name' => $name, 'item_count' => count($this->read($name))],
            $names,
        );
    }

    /** @param mixed $body decoded JSON body {"items": [...]} or null */
    public function create(string $name, mixed $body): array
    {
        $items = [];
        if ($body !== null) {
            $errors = [];
            $fields = self::bodyObject($body, $errors);
            if ($fields !== null && array_key_exists('items', $fields)) {
                $items = self::validateItems($fields['items'], ['body', 'items'], $errors);
            }
            if ($errors) {
                throw validationError($errors);
            }
        }
        $this->locked(function () use ($name, $items): void {
            if (is_file($this->path($name))) {
                throw new HttpError(409, "Channel '$name' already exists");
            }
            $this->write($name, $items);
        });
        return self::channel($name, $items);
    }

    public function get(string $name): array
    {
        return self::channel($name, $this->read($name));
    }

    /** @param mixed $body decoded JSON body {"name": ..., "items": [...]} */
    public function update(string $name, mixed $body): array
    {
        $errors = [];
        $newName = null;
        $newItems = null;
        if ($body === null) {
            $errors[] = fieldError('missing', ['body'], 'Field required');
        } else {
            $fields = self::bodyObject($body, $errors) ?? [];
            if (($fields['name'] ?? null) !== null) {
                if (!is_string($fields['name'])) {
                    $errors[] = fieldError('string_type', ['body', 'name'], 'Input should be a valid string');
                } elseif (!self::isValidName($fields['name'])) {
                    $errors[] = self::nameError(['body', 'name']);
                } else {
                    $newName = $fields['name'];
                }
            }
            if (($fields['items'] ?? null) !== null) {
                $newItems = self::validateItems($fields['items'], ['body', 'items'], $errors);
            }
        }
        if ($errors) {
            throw validationError($errors);
        }

        return $this->locked(function () use ($name, $newName, $newItems): array {
            $items = $this->read($name);
            $newName ??= $name;
            if ($newName !== $name) {
                if (is_file($this->path($newName))) {
                    throw new HttpError(409, "Channel '$newName' already exists");
                }
                rename($this->path($name), $this->path($newName));
            }
            if ($newItems !== null) {
                $items = $newItems;
                $this->write($newName, $items);
            }
            return self::channel($newName, $items);
        });
    }

    public function delete(string $name): void
    {
        $this->locked(function () use ($name): void {
            if (!is_file($this->path($name))) {
                throw new HttpError(404, "Channel '$name' not found");
            }
            unlink($this->path($name));
        });
    }

    /**
     * Append an item. For YouTube video URLs, empty title, description and image
     * are filled from the video page.
     *
     * @param mixed $body decoded JSON item
     */
    public function addItem(string $name, mixed $body): array
    {
        $errors = [];
        if ($body === null) {
            $errors[] = fieldError('missing', ['body'], 'Field required');
        } else {
            $item = self::validateItem($body, ['body'], $errors, titleRequired: false);
        }
        if ($errors) {
            throw validationError($errors);
        }
        if (!is_file($this->path($name))) {
            throw new HttpError(404, "Channel '$name' not found");
        }

        $videoId = YouTube::videoId($item['url']);
        if ($videoId !== null) {
            if ($item['image'] === '') {
                $item['image'] = sprintf(YouTube::THUMBNAIL_URL, $videoId);
            }
            if ($item['title'] === '' || $item['description'] === '') {
                try {
                    [$title, $description] = YouTube::fetchTitleAndDescription($videoId, $this->download);
                } catch (YouTubeError $error) {
                    throw new HttpError(502, $error->getMessage());
                }
                if ($item['title'] === '') {
                    $item['title'] = $title;
                }
                if ($item['description'] === '') {
                    $item['description'] = $description;
                }
            }
        }
        if ($item['title'] === '') {
            throw new HttpError(422, 'title is required unless url is a YouTube video');
        }
        $item['added'] ??= self::formatDateTime(new \DateTimeImmutable('@' . time()));
        // Validate again: fetched values must meet the same constraints.
        $item = self::validateItem((object) $item, ['body'], $errors);
        if ($errors) {
            throw validationError($errors);
        }

        return $this->locked(function () use ($name, $item): array {
            $items = [...$this->read($name), $item];
            $this->write($name, $items);
            return self::channel($name, $items);
        });
    }

    public function rss(string $name, string $selfUrl): string
    {
        return self::buildRss($name, $this->read($name), $selfUrl);
    }

    private function path(string $name): string
    {
        return "$this->directory/$name.json";
    }

    /** @return list<array<string, ?string>> */
    private function read(string $name): array
    {
        $path = $this->path($name);
        if (!is_file($path)) {
            throw new HttpError(404, "Channel '$name' not found");
        }
        $errors = [];
        try {
            $items = self::validateItems(json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR), [], $errors);
        } catch (\JsonException $error) {
            $errors[] = fieldError('json_invalid', [], $error->getMessage());
        }
        if ($errors) {
            $first = $errors[0];
            $location = $first['loc'] ? implode('.', $first['loc']) . ': ' : '';
            throw new HttpError(500, "Channel file '$name.json' is invalid: $location{$first['msg']}");
        }
        return $items;
    }

    /** Write atomically, so a crash never leaves a half-written channel file. */
    private function write(string $name, array $items): void
    {
        $stored = array_map(static fn (array $item): array => array_filter($item, static fn ($value) => $value !== null), $items);
        $path = $this->path($name);
        $temporaryPath = "$path.tmp";
        file_put_contents(
            $temporaryPath,
            json_encode($stored, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
        );
        rename($temporaryPath, $path);
    }

    /**
     * Serialize all read-modify-write operations on channel files, also across processes.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function locked(callable $operation): mixed
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0777, true) && !is_dir($this->directory)) {
            throw new \RuntimeException("Could not create channels directory $this->directory");
        }
        $lock = fopen("$this->directory/.lock", 'c');
        flock($lock, LOCK_EX);
        try {
            return $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function channel(string $name, array $items): array
    {
        return ['name' => $name, 'items' => $items];
    }

    /**
     * @param list<string|int> $loc
     * @return array<string, mixed>|null the fields of a JSON object
     */
    private static function bodyObject(mixed $body, array &$errors): ?array
    {
        if (!$body instanceof \stdClass) {
            $errors[] = fieldError('model_attributes_type', ['body'], 'Input should be a valid dictionary or object to extract fields from');
            return null;
        }
        return get_object_vars($body);
    }

    /**
     * @param list<string|int> $loc
     * @return list<array<string, ?string>>
     */
    private static function validateItems(mixed $data, array $loc, array &$errors): array
    {
        if (!is_array($data)) {
            $errors[] = fieldError('list_type', $loc, 'Input should be a valid list');
            return [];
        }
        $items = [];
        foreach (array_values($data) as $index => $itemData) {
            $item = self::validateItem($itemData, [...$loc, $index], $errors);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        return $items;
    }

    /**
     * Validate an item: strings are stripped, unknown keys are ignored.
     *
     * @param list<string|int> $loc
     * @return array<string, ?string>|null
     */
    private static function validateItem(mixed $data, array $loc, array &$errors, bool $titleRequired = true): ?array
    {
        if (!$data instanceof \stdClass) {
            $errors[] = fieldError('model_attributes_type', $loc, 'Input should be a valid dictionary or object to extract fields from');
            return null;
        }
        $fields = get_object_vars($data);
        $errorCount = count($errors);
        $item = [
            'title' => self::stringField($fields, 'title', $loc, $errors, $titleRequired, $titleRequired ? 1 : 0, 500),
            'url' => self::urlField($fields, 'url', $loc, $errors, true),
            'image' => self::urlField($fields, 'image', $loc, $errors, false),
            'description' => self::stringField($fields, 'description', $loc, $errors, false, 0, 20_000),
            'added' => self::dateTimeField($fields, 'added', $loc, $errors),
        ];
        return count($errors) === $errorCount ? $item : null;
    }

    /** @return ?string null if invalid, '' if missing and optional */
    private static function stringField(array $fields, string $key, array $loc, array &$errors, bool $required, int $minLength, int $maxLength): ?string
    {
        $loc = [...$loc, $key];
        if (!array_key_exists($key, $fields)) {
            if ($required) {
                $errors[] = fieldError('missing', $loc, 'Field required');
                return null;
            }
            return '';
        }
        $value = $fields[$key];
        if (!is_string($value)) {
            $errors[] = fieldError('string_type', $loc, 'Input should be a valid string');
            return null;
        }
        $value = preg_replace('/^\s+|\s+$/u', '', $value);
        $length = charLength($value);
        if ($length < $minLength) {
            $errors[] = fieldError('string_too_short', $loc, "String should have at least $minLength character" . ($minLength === 1 ? '' : 's'));
            return null;
        }
        if ($length > $maxLength) {
            $errors[] = fieldError('string_too_long', $loc, "String should have at most $maxLength characters");
            return null;
        }
        return $value;
    }

    private static function urlField(array $fields, string $key, array $loc, array &$errors, bool $required): ?string
    {
        $value = self::stringField($fields, $key, $loc, $errors, $required, 0, 2000);
        if ($value === null || ($value === '' && !$required) || isHttpUrl($value)) {
            return $value;
        }
        $errors[] = fieldError('value_error', [...$loc, $key], 'Value error, must be an absolute http or https URL');
        return null;
    }

    private static function dateTimeField(array $fields, string $key, array $loc, array &$errors): ?string
    {
        $value = $fields[$key] ?? null;
        if ($value === null) {
            return null;
        }
        $dateTime = is_string($value) ? self::parseDateTime($value) : null;
        if ($dateTime === null) {
            $errors[] = fieldError('datetime_parsing', [...$loc, $key], 'Input should be a valid datetime');
            return null;
        }
        return self::formatDateTime($dateTime);
    }

    private static function parseDateTime(string $value): ?\DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?$/Di', $value) !== 1) {
            return null;
        }
        try {
            // Times without an offset are taken as UTC.
            $dateTime = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
        // Rejects overflowing dates like February 30, which PHP would silently roll over.
        $problems = \DateTimeImmutable::getLastErrors();
        return $problems && ($problems['warning_count'] || $problems['error_count']) ? null : $dateTime;
    }

    /** ISO 8601: "2026-12-01T13:13:35Z" or "...+02:00". */
    private static function formatDateTime(\DateTimeImmutable $dateTime): string
    {
        $formatted = $dateTime->format('Y-m-d\TH:i:s');
        if ((int) $dateTime->format('u') !== 0) {
            $formatted .= '.' . $dateTime->format('u');
        }
        return $formatted . ($dateTime->getOffset() === 0 ? 'Z' : $dateTime->format('P'));
    }

    private static function mediaType(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return self::MEDIA_TYPES[$extension] ?? 'application/octet-stream';
    }

    private static function buildRss(string $name, array $items, string $selfUrl): string
    {
        $document = new \DOMDocument('1.0', 'utf-8');
        $rss = $document->createElement('rss');
        $document->appendChild($rss);
        $rss->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:atom', self::ATOM_NS);
        $rss->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:itunes', self::ITUNES_NS);
        $rss->setAttribute('version', '2.0');

        $channel = self::addElement($rss, 'channel');
        self::addElement($channel, 'title', $name);
        self::addElement($channel, 'link', $selfUrl);
        self::addElement($channel, 'description', "RSSman channel $name");
        self::addElement($channel, 'atom:link', null, ['href' => $selfUrl, 'rel' => 'self', 'type' => 'application/rss+xml'], self::ATOM_NS);

        $newestFirst = array_reverse($items);
        foreach ($newestFirst as $item) {
            if ($item['image'] !== '') {
                self::addElement($channel, 'itunes:image', null, ['href' => $item['image']], self::ITUNES_NS);
                break;
            }
        }

        foreach ($newestFirst as $item) {
            $element = self::addElement($channel, 'item');
            self::addElement($element, 'title', $item['title']);
            self::addElement($element, 'link', $item['url']);
            if ($item['description'] !== '') {
                self::addElement($element, 'description', $item['description']);
            }
            self::addElement($element, 'guid', $item['url'], ['isPermaLink' => 'false']);
            if ($item['added'] !== null) {
                $added = new \DateTimeImmutable($item['added']);
                self::addElement($element, 'pubDate', $added->format(DATE_RFC2822));
            }
            // The file size is unknown without downloading it; 0 is accepted by podcast apps.
            self::addElement($element, 'enclosure', null, ['url' => $item['url'], 'type' => self::mediaType($item['url']), 'length' => '0']);
            if ($item['image'] !== '') {
                self::addElement($element, 'itunes:image', null, ['href' => $item['image']], self::ITUNES_NS);
            }
        }

        return $document->saveXML();
    }

    /** @param array<string, string> $attributes */
    private static function addElement(\DOMElement $parent, string $name, ?string $text = null, array $attributes = [], ?string $namespace = null): \DOMElement
    {
        $document = $parent->ownerDocument;
        $element = $namespace === null ? $document->createElement($name) : $document->createElementNS($namespace, $name);
        $parent->appendChild($element);
        if ($text !== null) {
            // A text node, so "&" and "<" are escaped (createElement's value argument doesn't).
            $element->appendChild($document->createTextNode($text));
        }
        foreach ($attributes as $attribute => $value) {
            $element->setAttribute($attribute, $value);
        }
        return $element;
    }
}
