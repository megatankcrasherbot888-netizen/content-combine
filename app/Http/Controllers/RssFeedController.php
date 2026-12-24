<?php

namespace App\Http\Controllers;

use App\Models\Channel;
use App\Models\PostTarget;
use App\Services\MediaStorageService;
use App\Services\TextFormattingService;
use DOMDocument;
use Illuminate\Http\Response;

class RssFeedController extends Controller
{
    public function show(
        string $slug,
        MediaStorageService $mediaStorage,
        TextFormattingService $formatter
    ): Response {
        $channel = Channel::query()
            ->where('platform', 'rss')
            ->where('external_id', $slug)
            ->where('is_active', true)
            ->firstOrFail();

        $targets = PostTarget::query()
            ->where('channel_id', $channel->id)
            ->where('status', 'published')
            ->with(['post.media'])
            ->orderByDesc('published_at')
            ->limit(50)
            ->get();

        $feedUrl = route('rss.feed', ['slug' => $channel->external_id]);
        $language = (string) ($channel->settings['language'] ?? 'ru');

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $rss = $dom->createElement('rss');
        $rss->setAttribute('version', '2.0');
        $rss->setAttribute('xmlns:atom', 'http://www.w3.org/2005/Atom');
        $dom->appendChild($rss);

        $channelNode = $dom->createElement('channel');
        $rss->appendChild($channelNode);

        $channelNode->appendChild($dom->createElement('title', $this->xmlText($channel->name)));
        $channelNode->appendChild($dom->createElement('link', $this->xmlText($feedUrl)));
        $channelNode->appendChild($dom->createElement('description', $this->xmlText("RSS-лента канала {$channel->name}")));
        $channelNode->appendChild($dom->createElement('language', $this->xmlText($language)));

        $atomLink = $dom->createElement('atom:link');
        $atomLink->setAttribute('href', $feedUrl);
        $atomLink->setAttribute('rel', 'self');
        $atomLink->setAttribute('type', 'application/rss+xml');
        $channelNode->appendChild($atomLink);

        foreach ($targets as $target) {
            $post = $target->post;
            if ($post === null) {
                continue;
            }

            $item = $dom->createElement('item');
            $body = $target->adapted_body ?: $post->body;
            $title = $post->title ?: mb_substr(trim(strip_tags($body)), 0, 80);
            $itemLink = $target->external_url ?: "{$feedUrl}#post-{$post->id}";

            $item->appendChild($dom->createElement('title', $this->xmlText($title)));
            $item->appendChild($dom->createElement('link', $this->xmlText($itemLink)));

            $guid = $dom->createElement('guid', $this->xmlText($target->external_post_id ?: "rss-{$channel->id}-{$post->id}"));
            $guid->setAttribute('isPermaLink', 'false');
            $item->appendChild($guid);

            $pubDate = ($target->published_at ?? $post->created_at ?? now('UTC'))
                ->copy()
                ->setTimezone('UTC')
                ->toRfc2822String();
            $item->appendChild($dom->createElement('pubDate', $pubDate));

            $description = $dom->createElement('description');
            $description->appendChild($dom->createCDATASection($formatter->toHtml($body)));
            $item->appendChild($description);

            foreach ($post->media as $media) {
                $enclosureUrl = $mediaStorage->url($media->path, $media->disk);
                if (str_starts_with($enclosureUrl, '/')) {
                    $enclosureUrl = url($enclosureUrl);
                }

                $enclosure = $dom->createElement('enclosure');
                $enclosure->setAttribute('url', $enclosureUrl);
                $enclosure->setAttribute('length', (string) $media->size);
                $enclosure->setAttribute('type', $media->mime_type);
                $item->appendChild($enclosure);
            }

            $channelNode->appendChild($item);
        }

        return response($dom->saveXML() ?: '', 200, [
            'Content-Type' => 'application/rss+xml; charset=UTF-8',
        ]);
    }

    private function xmlText(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
