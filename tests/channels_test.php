<?php

declare(strict_types=1);

const EPISODE_1 = [
    'title' => 'First episode',
    'url' => 'https://example.com/media/one.mp3',
    'image' => 'https://example.com/one.jpg',
    'description' => 'The first one',
];
const EPISODE_2 = [
    'title' => 'Second episode',
    'url' => 'https://example.com/media/two.mp4',
    'image' => '',
    'description' => '',
];

function channelClient(): TestClient
{
    return new TestClient(static function (string $url): string {
        throw new AssertionFailed("unexpected download of $url");
    });
}

$tests = [
    'create, list and get channel' => function (): void {
        $client = channelClient();
        assertSame([], responseJson($client->request('GET', '/channel')));

        $response = $client->post('/channel/my-show');
        assertSame(201, $response->status);
        assertSame(['name' => 'my-show', 'items' => []], responseJson($response));
        assertSame([], $client->storedItems('my-show'));

        $client->post('/channel/Another_1');
        assertSame(
            [['name' => 'Another_1', 'item_count' => 0], ['name' => 'my-show', 'item_count' => 0]],
            responseJson($client->request('GET', '/channel')),
        );
        assertSame(['name' => 'my-show', 'items' => []], responseJson($client->request('GET', '/channel/my-show')));
    },

    'create with items' => function (): void {
        $client = channelClient();
        $response = $client->post('/channel/show', ['items' => [EPISODE_1]]);
        assertSame(201, $response->status);
        assertSame([EPISODE_1], $client->storedItems('show'));
        assertSame([EPISODE_1 + ['added' => null]], responseJson($response)['items']);
    },

    'create existing channel returns 409' => function (): void {
        $client = channelClient();
        $client->post('/channel/show');
        assertSame(409, $client->post('/channel/show')->status);
    },

    'invalid channel names are rejected' => function (): void {
        foreach (['..', '.hidden', 'with%20space', str_repeat('a', 65), '%C3%BCmlaut', '-dash', 'a%2Fb', 'a%0A'] as $name) {
            $client = channelClient();
            $status = $client->post("/channel/$name")->status;
            assertTrue(in_array($status, [404, 405, 422], true), "$name: $status");
            assertTrue(!file_exists($client->channelsDirectory), "$name created the channels directory");
        }
    },

    'unknown channel returns 404' => function (): void {
        $client = channelClient();
        assertSame(404, $client->request('GET', '/channel/nope')->status);
        assertSame(404, $client->request('GET', '/channel/nope/rss')->status);
        assertSame(404, $client->request('GET', '/c/nope')->status);
        assertSame(404, $client->delete('/channel/nope')->status);
        assertSame(404, $client->put('/channel/nope', ['name' => 'x'])->status);
        assertSame(404, $client->post('/channel/nope/additem', EPISODE_1)->status);
    },

    'unknown routes and methods' => function (): void {
        $client = channelClient();
        assertSame(404, $client->request('GET', '/nothing')->status);
        assertSame(405, $client->request('PATCH', '/channel/show')->status);
        assertSame(405, $client->request('GET', '/channel/show/additem')->status);
    },

    'add item appends and sets added' => function (): void {
        $client = channelClient();
        $client->post('/channel/show');

        $response = $client->post('/channel/show/additem', EPISODE_1);
        assertSame(201, $response->status);
        $client->post('/channel/show/additem', EPISODE_2);

        $items = $client->storedItems('show');
        assertSame(['First episode', 'Second episode'], array_column($items, 'title'));
        assertSame(EPISODE_1['url'], $items[0]['url']);
        assertSame(EPISODE_1['image'], $items[0]['image']);
        assertSame(EPISODE_1['description'], $items[0]['description']);
        assertTrue((bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $items[0]['added']), $items[0]['added']);
        assertSame([['name' => 'show', 'item_count' => 2]], responseJson($client->request('GET', '/channel')));
    },

    'add item strips whitespace and keeps given added' => function (): void {
        $client = channelClient();
        $client->post('/channel/show');
        $client->post('/channel/show/additem', ['title' => '  Spaced  ', 'url' => ' https://example.com/a.mp3 ', 'added' => '2024-05-06T07:08:09+02:00']);
        $items = $client->storedItems('show');
        assertSame('Spaced', $items[0]['title']);
        assertSame('https://example.com/a.mp3', $items[0]['url']);
        assertSame('2024-05-06T07:08:09+02:00', $items[0]['added']);
        assertSame(['Mon, 06 May 2024 07:08:09 +0200'], xpathValues($client->request('GET', '/c/show')->body, '//item/pubDate'));
    },

    'add invalid item returns 422' => function (): void {
        $invalidItems = [
            ['title' => '   '] + EPISODE_1,
            ['url' => 'javascript:alert(1)'] + EPISODE_1,
            ['url' => 'file:///etc/passwd'] + EPISODE_1,
            ['image' => 'not a url'] + EPISODE_1,
            ['title' => 5] + EPISODE_1,
            ['added' => '2024-02-30T00:00:00Z'] + EPISODE_1,
            ['added' => 'tomorrow'] + EPISODE_1,
            array_diff_key(EPISODE_1, ['url' => true]),
            [EPISODE_1],
        ];
        foreach ($invalidItems as $index => $item) {
            $client = channelClient();
            $client->post('/channel/show');
            assertSame(422, $client->post('/channel/show/additem', $item)->status, "item $index");
            assertSame([], $client->storedItems('show'));
        }
    },

    'missing or invalid JSON body returns 422' => function (): void {
        $client = channelClient();
        $client->post('/channel/show');
        assertSame(422, $client->send('POST', '/channel/show/additem', '')->status);
        assertSame(422, $client->send('POST', '/channel/show/additem', '{"title": ')->status);
        assertSame(422, $client->send('PUT', '/channel/show', 'null')->status);
        assertSame(422, $client->send('POST', '/channel/other', '[1]')->status);
        assertSame([], $client->storedItems('show'));
    },

    'update items' => function (): void {
        $client = channelClient();
        $client->post('/channel/show', ['items' => [EPISODE_1, EPISODE_2]]);
        $response = $client->put('/channel/show', ['items' => [EPISODE_2]]);
        assertSame(200, $response->status);
        assertSame([EPISODE_2], $client->storedItems('show'));
    },

    'rename renames file' => function (): void {
        $client = channelClient();
        $client->post('/channel/old-name', ['items' => [EPISODE_1]]);

        $response = $client->put('/channel/old-name', ['name' => 'new-name']);
        assertSame(200, $response->status);
        assertSame('new-name', responseJson($response)['name']);
        assertTrue(!file_exists("$client->channelsDirectory/old-name.json"));
        assertSame([EPISODE_1], $client->storedItems('new-name'));
        assertSame(404, $client->request('GET', '/channel/old-name')->status);
    },

    'rename to existing channel returns 409' => function (): void {
        $client = channelClient();
        $client->post('/channel/one', ['items' => [EPISODE_1]]);
        $client->post('/channel/two');

        assertSame(409, $client->put('/channel/one', ['name' => 'two'])->status);
        assertSame([EPISODE_1], $client->storedItems('one'));
        assertSame([], $client->storedItems('two'));
    },

    'rename to invalid name returns 422' => function (): void {
        $client = channelClient();
        $client->post('/channel/one');
        assertSame(422, $client->put('/channel/one', ['name' => '../etc/passwd'])->status);
    },

    'delete channel' => function (): void {
        $client = channelClient();
        $client->post('/channel/show');
        $response = $client->delete('/channel/show');
        assertSame(204, $response->status);
        assertSame('', $response->body);
        assertTrue(!file_exists("$client->channelsDirectory/show.json"));
        assertSame([], responseJson($client->request('GET', '/channel')));
    },

    'RSS feed' => function (): void {
        $client = channelClient();
        $client->post('/channel/show');
        $client->post('/channel/show/additem', EPISODE_1);
        $client->post('/channel/show/additem', EPISODE_2);

        $response = $client->request('GET', '/channel/show/rss');
        assertSame(200, $response->status);
        assertSame('application/rss+xml; charset=utf-8', $response->headers['Content-Type']);
        $content = $response->body;
        assertContains('<itunes:image ', $content);
        assertContains('<atom:link ', $content);
        // Namespaces are only declared once, on the root element.
        assertSame(1, substr_count($content, 'xmlns:atom='));
        assertSame(1, substr_count($content, 'xmlns:itunes='));

        assertSame(['show'], xpathValues($content, '/rss/channel/title'));
        assertSame(['http://testserver/channel/show/rss'], xpathValues($content, '/rss/channel/atom:link/@href'));
        assertSame([EPISODE_1['image']], xpathValues($content, '/rss/channel/itunes:image/@href'));
        // Newest first.
        assertSame(['Second episode', 'First episode'], xpathValues($content, '/rss/channel/item/title'));
        assertSame(
            [EPISODE_2['url'], 'video/mp4', '0'],
            xpathValues($content, '/rss/channel/item[1]/enclosure/@*[name()="url" or name()="type" or name()="length"]'),
        );
        assertSame([], xpathValues($content, '/rss/channel/item[1]/description'));
        assertSame([], xpathValues($content, '/rss/channel/item[1]/itunes:image'));
        assertSame(['audio/mpeg'], xpathValues($content, '/rss/channel/item[2]/enclosure/@type'));
        assertSame(['The first one'], xpathValues($content, '/rss/channel/item[2]/description'));
        assertSame([EPISODE_1['image']], xpathValues($content, '/rss/channel/item[2]/itunes:image/@href'));
        assertSame([EPISODE_1['url']], xpathValues($content, '/rss/channel/item[2]/guid'));
        assertTrue(str_ends_with(xpathValues($content, '/rss/channel/item[2]/pubDate')[0], '+0000'));
    },

    'short RSS URL returns same feed' => function (): void {
        $client = channelClient();
        $client->post('/channel/show', ['items' => [EPISODE_1]]);
        $longForm = $client->request('GET', '/channel/show/rss');
        $shortForm = $client->request('GET', '/c/show');
        assertSame(200, $shortForm->status);
        assertSame($longForm->headers['Content-Type'], $shortForm->headers['Content-Type']);
        // Only the self link differs.
        assertSame($longForm->body, str_replace('/c/show', '/channel/show/rss', $shortForm->body));
    },

    'RSS escapes content' => function (): void {
        $client = channelClient();
        $client->post('/channel/show', ['items' => [['title' => '<script>&', 'description' => 'a < b'] + EPISODE_1]]);
        $content = $client->request('GET', '/c/show')->body;
        assertSame(['<script>&'], xpathValues($content, '//item/title'));
        assertSame(['a < b'], xpathValues($content, '//item/description'));
    },

    'reads channel files with other JSON formatting' => function (): void {
        $client = channelClient();
        mkdir($client->channelsDirectory);
        file_put_contents("$client->channelsDirectory/py.json", <<<'JSON'
            [
              {
                "title": "From Python",
                "url": "https://example.com/a.mp3",
                "image": "",
                "description": "",
                "added": "2026-12-01T13:13:35Z"
              }
            ]
            JSON);
        $items = responseJson($client->request('GET', '/channel/py'))['items'];
        assertSame('2026-12-01T13:13:35Z', $items[0]['added']);
        assertSame(['Tue, 01 Dec 2026 13:13:35 +0000'], xpathValues($client->request('GET', '/c/py')->body, '//item/pubDate'));
    },

    'invalid channel file returns 500' => function (): void {
        $client = channelClient();
        mkdir($client->channelsDirectory);
        file_put_contents("$client->channelsDirectory/bad.json", '{"not": "a list"}');
        $response = $client->request('GET', '/channel/bad');
        assertSame(500, $response->status);
        assertContains("'bad.json' is invalid", responseJson($response)['detail']);
    },
];

return $tests;
