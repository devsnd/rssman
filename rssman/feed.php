<?php

declare(strict_types=1);

namespace RssMan;

/** The supplied feed URL is not an absolute http(s) URL. */
final class InvalidUrlError extends \InvalidArgumentException
{
}

/** The feed could not be downloaded or is not a valid feed. */
final class FeedError extends \RuntimeException
{
}

/** A regular expression is invalid or failed while matching (e.g. backtrack limit). */
final class RegexError extends \RuntimeException
{
}

/**
 * Download RSS 2.0, RSS 1.0 (RDF) and Atom feeds, read their episodes as items and
 * build RSS 2.0 feeds from items. Filtered feeds and channels share the same builder.
 *
 * Items are associative arrays with the keys title, url, image, description and
 * added (ISO 8601 string or null).
 */
final class Feed
{
    public const FETCH_TIMEOUT_SECONDS = 20;
    public const MAX_FEED_BYTES = 20 * 1024 * 1024;
    public const USER_AGENT = 'rssman/0.1 (+feed filter)';
    public const ITUNES_NS = 'http://www.itunes.com/dtds/podcast-1.0.dtd';
    public const ATOM_NS = 'http://www.w3.org/2005/Atom';

    /** Item fields that filters can match. */
    public const FIELDS = ['title', 'description'];

    /** Local names of episode elements whose text is the description, by preference (YouTube: media:description). */
    private const DESCRIPTION_TAGS = ['description', 'summary', 'content', 'encoded'];
    private const DATE_TAGS = ['published', 'pubDate', 'date', 'updated'];

    /** File extension => enclosure media type. */
    private const ENCLOSURE_TYPES = [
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

    public static function download(string $url): string
    {
        if (!isHttpUrl($url)) {
            throw new InvalidUrlError('URL must be an absolute http or https URL');
        }

        // cURL instead of fopen(), because shared hosts often disable allow_url_fopen.
        $data = '';
        $tooLarge = false;
        $status = null;
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            // Only http(s), also when following redirects (never file:// etc.).
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => self::FETCH_TIMEOUT_SECONDS,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_ENCODING => '', // Accept all compressions cURL supports.
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$status): int {
                // Keep the status line of the last response, i.e. after redirects.
                if (preg_match('~^HTTP/\S+\s+(\d{3})\s*(.*?)\s*$~', $header, $match)) {
                    $status = $match;
                }
                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$data, &$tooLarge): int {
                $data .= $chunk;
                if (strlen($data) > self::MAX_FEED_BYTES) {
                    $tooLarge = true;
                    return 0; // Aborts the transfer.
                }
                return strlen($chunk);
            },
        ]);
        $completed = curl_exec($curl);

        if ($tooLarge) {
            throw new FeedError('Response is larger than ' . self::MAX_FEED_BYTES . ' bytes');
        }
        if ($completed === false) {
            throw new FeedError("Could not download $url: " . curl_error($curl));
        }
        if ($status !== null && (int) $status[1] >= 400) {
            $reason = $status[2] === '' ? '' : ": {$status[2]}";
            throw new FeedError("Could not download $url: HTTP Error {$status[1]}$reason");
        }
        return $data;
    }

    /**
     * Turn a user-supplied regular expression into a PCRE pattern.
     *
     * @throws RegexError if the expression is invalid
     */
    public static function compilePattern(string $pattern, bool $caseSensitive): string
    {
        // Escape the delimiter, but leave escape sequences like "\~" or "\\" alone.
        $escaped = '';
        $length = strlen($pattern);
        for ($i = 0; $i < $length; $i++) {
            $char = $pattern[$i];
            if ($char === '\\' && $i + 1 < $length) {
                $escaped .= $char . $pattern[++$i];
            } elseif ($char === '~') {
                $escaped .= '\~';
            } else {
                $escaped .= $char;
            }
        }
        $regex = '~' . $escaped . '~u' . ($caseSensitive ? '' : 'i');

        $error = null;
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error = $message;
            return true;
        });
        try {
            $result = preg_match($regex, '');
        } finally {
            restore_error_handler();
        }
        if ($result === false) {
            throw new RegexError(preg_replace('/^preg_match\(\): /', '', $error ?? preg_last_error_msg()));
        }
        return $regex;
    }

    /**
     * Read the episodes of an RSS or Atom feed as items, in feed order.
     *
     * @return array{title: string, description: string, image: string, items: list<array<string, ?string>>}
     */
    public static function read(string $data): array
    {
        $root = self::parse($data)->documentElement;
        if (!in_array($root->localName, ['rss', 'feed', 'RDF'], true)) {
            throw new FeedError('Document is not an RSS or Atom feed');
        }
        $channel = null;
        foreach (self::childElements($root) as $child) {
            if ($child->localName === 'channel') {
                $channel = $child;
                break;
            }
        }

        // Episodes are children of <feed> (Atom), <rdf:RDF> (RSS 1.0) or <rss><channel> (RSS 2.0).
        $items = [];
        foreach ($channel === null ? [$root] : [$root, $channel] as $container) {
            foreach (self::childElements($container) as $episode) {
                if (in_array($episode->localName, ['item', 'entry'], true)) {
                    $items[] = [
                        'title' => self::firstText($episode, ['title']),
                        'url' => self::episodeUrl($episode),
                        'image' => self::episodeImage($episode),
                        'description' => self::firstText($episode, self::DESCRIPTION_TAGS),
                        'added' => self::episodeDate($episode),
                    ];
                }
            }
        }

        // Feed information is in <channel> (RSS) or the root element (Atom).
        $info = $channel ?? $root;
        $title = self::childText($info, ['title']);
        return [
            'title' => $title,
            'description' => self::childText($info, ['description', 'subtitle']) ?: $title,
            'image' => self::feedImage($info),
            'items' => $items,
        ];
    }

    /**
     * Keep the items that match $include (if set) and don't match $exclude, both PCRE
     * patterns from compilePattern().
     *
     * @param list<array<string, ?string>> $items
     * @param list<string> $fields the item fields to match, see FIELDS
     * @return list<array<string, ?string>>
     */
    public static function filterItems(array $items, ?string $include, ?string $exclude, array $fields): array
    {
        $kept = [];
        foreach ($items as $item) {
            $text = implode("\n", array_map(static fn (string $field): string => $item[$field], $fields));
            if (($include === null || self::matches($include, $text))
                && ($exclude === null || !self::matches($exclude, $text))) {
                $kept[] = $item;
            }
        }
        return $kept;
    }

    /**
     * Build an RSS 2.0 feed; each item's URL is its link, guid and enclosure.
     *
     * @param string $image channel artwork, '' for the first item image
     * @param list<array<string, ?string>> $items in feed order, i.e. newest first
     */
    public static function buildRss(string $title, string $description, string $image, array $items, string $selfUrl): string
    {
        $document = new \DOMDocument('1.0', 'utf-8');
        $rss = $document->createElement('rss');
        $document->appendChild($rss);
        $rss->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:atom', self::ATOM_NS);
        $rss->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:itunes', self::ITUNES_NS);
        $rss->setAttribute('version', '2.0');

        $channel = self::addElement($rss, 'channel');
        self::addElement($channel, 'title', $title);
        self::addElement($channel, 'link', $selfUrl);
        self::addElement($channel, 'description', $description);
        self::addElement($channel, 'atom:link', null, ['href' => $selfUrl, 'rel' => 'self', 'type' => 'application/rss+xml'], self::ATOM_NS);

        if ($image === '') {
            foreach ($items as $item) {
                if ($item['image'] !== '') {
                    $image = $item['image'];
                    break;
                }
            }
        }
        if ($image !== '') {
            self::addElement($channel, 'itunes:image', null, ['href' => $image], self::ITUNES_NS);
        }

        foreach ($items as $item) {
            $element = self::addElement($channel, 'item');
            self::addElement($element, 'title', $item['title']);
            if ($item['url'] !== '') {
                self::addElement($element, 'link', $item['url']);
            }
            if ($item['description'] !== '') {
                self::addElement($element, 'description', $item['description']);
            }
            if ($item['url'] !== '') {
                self::addElement($element, 'guid', $item['url'], ['isPermaLink' => 'false']);
            }
            if ($item['added'] !== null) {
                $added = new \DateTimeImmutable($item['added']);
                self::addElement($element, 'pubDate', $added->format(DATE_RFC2822));
            }
            if ($item['url'] !== '') {
                // The file size is unknown without downloading it; 0 is accepted by podcast apps.
                self::addElement($element, 'enclosure', null, ['url' => $item['url'], 'type' => self::enclosureType($item['url']), 'length' => '0']);
            }
            if ($item['image'] !== '') {
                self::addElement($element, 'itunes:image', null, ['href' => $item['image']], self::ITUNES_NS);
            }
        }

        return $document->saveXML();
    }

    private static function parse(string $data): \DOMDocument
    {
        if (trim($data) === '') {
            throw new FeedError('Feed is empty');
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            // No LIBXML_NOENT/LIBXML_DTDLOAD: external entities are never loaded.
            $loaded = $document->loadXML($data, LIBXML_NONET);
            $errors = libxml_get_errors();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || $document->documentElement === null) {
            $message = isset($errors[0])
                ? trim($errors[0]->message) . " (line {$errors[0]->line})"
                : 'unknown error';
            throw new FeedError("Feed is not valid XML: $message");
        }
        return $document;
    }

    private static function matches(string $regex, string $text): bool
    {
        $result = preg_match($regex, $text);
        if ($result === false) {
            throw new RegexError(preg_last_error_msg());
        }
        return $result === 1;
    }

    /** @return list<\DOMElement> a snapshot, so elements can be removed while iterating */
    private static function childElements(\DOMElement $parent): array
    {
        $children = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement) {
                $children[] = $node;
            }
        }
        return $children;
    }

    /** Remove the element and the whitespace after it, so no blank lines pile up. */
    private static function remove(\DOMElement $element): void
    {
        $next = $element->nextSibling;
        if ($next instanceof \DOMText && trim($next->data) === '') {
            $next->parentNode->removeChild($next);
        }
        $element->parentNode->removeChild($element);
    }
}
__REMOVE_MARKER__
