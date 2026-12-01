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

/** Download and filter RSS 2.0, RSS 1.0 (RDF) and Atom feeds. */
final class Feed
{
    public const FETCH_TIMEOUT_SECONDS = 20;
    public const MAX_FEED_BYTES = 20 * 1024 * 1024;
    public const USER_AGENT = 'rssman/0.1 (+feed filter)';

    /** Root element local name => response media type. */
    public const MEDIA_TYPES = [
        'rss' => 'application/rss+xml',
        'feed' => 'application/atom+xml',
        'RDF' => 'application/rdf+xml',
    ];

    /** Episode elements: <item> (RSS) and <entry> (Atom). */
    public const EPISODE_TAGS = ['item', 'entry'];

    /** Filterable field => local names of the elements inside an episode that are matched. */
    public const FIELD_TAGS = [
        'title' => ['title'],
        'description' => ['description', 'summary', 'content', 'encoded', 'subtitle'],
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
     * Remove all episodes not matching $include or matching $exclude (PCRE patterns
     * from compilePattern()).
     *
     * @param list<string> $fields keys of FIELD_TAGS
     * @return array{0: string, 1: string} the serialized feed and its media type
     */
    public static function filter(string $data, ?string $include, ?string $exclude, array $fields): array
    {
        $document = self::parse($data);
        $root = $document->documentElement;

        $mediaType = self::MEDIA_TYPES[$root->localName] ?? null;
        if ($mediaType === null) {
            throw new FeedError('Document is not an RSS or Atom feed');
        }

        $tags = array_merge(...array_map(static fn (string $field): array => self::FIELD_TAGS[$field], $fields));
        // Episodes are children of <feed> (Atom), <rdf:RDF> (RSS 1.0) or <rss><channel> (RSS 2.0).
        $containers = [$root];
        foreach (self::childElements($root) as $child) {
            if ($child->localName === 'channel') {
                $containers[] = $child;
            }
        }

        foreach ($containers as $container) {
            foreach (self::childElements($container) as $episode) {
                if (!in_array($episode->localName, self::EPISODE_TAGS, true)) {
                    continue;
                }
                $texts = [];
                foreach ($episode->getElementsByTagName('*') as $element) {
                    if (in_array($element->localName, $tags, true)) {
                        $texts[] = $element->textContent;
                    }
                }
                $text = implode("\n", $texts);
                if (($include !== null && !self::matches($include, $text))
                    || ($exclude !== null && self::matches($exclude, $text))) {
                    self::remove($episode);
                }
            }
        }

        // Always respond in UTF-8, whatever the encoding of the original feed.
        $document->encoding = 'UTF-8';
        return [$document->saveXML(), $mediaType];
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
