<?php

namespace App\Repository;

use App\Models\Content;
use App\Interface\ContentPipelineInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
// ... (Placeholder for external client imports, e.g. use App\External\GeminiClient;) ...

class EloquentContentPipelineRepository implements ContentPipelineInterface
{
    protected $model;

    // Direct Constructor Injection of the Model
    public function __construct(Content $model)
    {
        $this->model = $model;
    }

    // THE TWO REQUIRED CONTENT PIPELINE FUNCTIONS:

    /**
     * Pushes a single content entry to specified AI processors for analysis.
     * (Direct Implementation/Placeholders for serious architecture)
     */
 

public function ProcessContentEntry(int $id, array $processors)
    {
        $content = $this->model->find($id);
        if (!$content) {
            return false;
        }

        return DB::transaction(function () use ($content, $processors) {
            $apiKey = (string) config('central.gemini_key', '');
            $activeModel = (string) config('central.default_model', 'gemini-2.5-flash');

            $contextChunks = [];
            $scrapedUrlSections = [];

            if (!empty($content->title)) {
                $contextChunks[] = "Title: {$content->title}";
            }

            if (!empty($content->content)) {
                $contextChunks[] = "Existing Content:\n{$content->content}";
            }

            foreach (['url_one', 'url_two', 'url_three'] as $urlCol) {
                $url = trim((string) ($content->{$urlCol} ?? ''));
                if ($url === '') {
                    continue;
                }

                if (!preg_match('#^https?://#i', $url)) {
                    $scrapedUrlSections[] = "<strong>{$urlCol}</strong>: " . e($url) . "<br><em>Skipped (invalid http/https URL).</em>";
                    continue;
                }

                $contextChunks[] = "Source URL ({$urlCol}): {$url}";

                $scrapedText = $this->extractTextFromUrl($url);
                if ($scrapedText !== '') {
                    $contextChunks[] = "Scraped Content ({$urlCol} - {$url}):\n{$scrapedText}";
                    $scrapedUrlSections[] = "<strong>{$urlCol}</strong>: <a href=\"" . e($url) . "\" target=\"_blank\">" . e($url) . "</a><br>"
                        . nl2br(e(mb_substr($scrapedText, 0, 1500)));
                } else {
                    $scrapedUrlSections[] = "<strong>{$urlCol}</strong>: <a href=\"" . e($url) . "\" target=\"_blank\">" . e($url) . "</a><br><em>No text extracted (blocked, empty, or timed out).</em>";
                }
            }

            $combinedContext = implode("\n\n", $contextChunks);

            foreach ($processors as $processor) {
                $aiOutput = null;

                if ($apiKey !== '') {
                    $response = Http::timeout(45)
                        ->withHeaders(['x-goog-api-key' => $apiKey])
                        ->post(
                            "https://generativelanguage.googleapis.com/v1beta/models/{$activeModel}:generateContent",
                            [
                                'contents' => [
                                    [
                                        'role' => 'user',
                                        'parts' => [
                                            [
                                                'text' => "Run processor [{$processor}] on the record and scraped URL content below. Provide a clear summary including key facts from the scraped URLs.\n\n{$combinedContext}",
                                            ],
                                        ],
                                    ],
                                ],
                                'generationConfig' => [
                                    'temperature' => 0.2,
                                ],
                            ]
                        );

                    if ($response->successful()) {
                        $aiOutput = data_get($response->json(), 'candidates.0.content.parts.0.text');
                    }
                }

                if (!is_string($aiOutput) || trim($aiOutput) === '') {
                    $aiOutput = "[CONTENT PROCESSOR: {$processor}] Entry #{$content->id} processed.";
                }

                $cleanOutput = trim($aiOutput);

                $descriptionSections = [
                    "<div><strong>Processor ({$processor})</strong><br>" . nl2br(e(mb_substr($cleanOutput, 0, 1200))) . '</div>',
                ];

                if (!empty($scrapedUrlSections)) {
                    $descriptionSections[] = '<div><strong>Scraped URLs</strong><br><br>' . implode("<br><hr class=\"my-2 border-gray-200\"><br>", $scrapedUrlSections) . '</div>';
                } else {
                    $descriptionSections[] = '<div><strong>Scraped URLs</strong><br><em>No URL content scraped.</em></div>';
                }

                $formattedDescription = mb_substr(
                    implode("\n<hr class=\"my-3 border-gray-300\">\n", $descriptionSections),
                    0,
                    6000
                );

                $content->update([
                    'content'     => ($content->content ?? '') . "\n\n" . $cleanOutput,
                    'description' => $formattedDescription,
                ]);

                $content->refresh();
            }

            return $content;
        });
    }

    /**
     * Fetch a URL, strip scripts/styles/tags, and return clean text (cached for 30 minutes).
     */


    protected function fetchUrlExcerpt(string $url): string
    {
        $cleanUrl = trim($url);
        if (!preg_match('#^https?://#i', $cleanUrl)) {
            return '';
        }

        $path = (string) parse_url($cleanUrl, PHP_URL_PATH);
        if (preg_match('/\.pdf$/i', $path)) {
            return 'PDF file linked — text preview skipped.';
        }

        $cacheKey = 'rag_url_preview_v3_' . md5($cleanUrl);

        return (string) Cache::remember($cacheKey, now()->addMinutes(30), function () use ($cleanUrl) {
            try {
                $res = Http::timeout(6)
                    ->withHeaders([
                        'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                        'Accept'     => 'text/html,application/xhtml+xml,text/plain;q=0.9,*/*;q=0.8',
                    ])
                    ->get($cleanUrl);

                if (!$res->successful()) {
                    return '';
                }

                $contentType = strtolower((string) $res->header('Content-Type'));
                if (
                    str_contains($contentType, 'application/pdf')
                    || str_contains($contentType, 'application/octet-stream')
                    || str_contains($contentType, 'image/')
                    || str_contains($contentType, 'video/')
                    || str_contains($contentType, 'audio/')
                ) {
                    return 'Attached file linked — text preview skipped.';
                }

                $body = (string) $res->body();
                if ($body === '' || str_starts_with(ltrim($body), '%PDF-')) {
                    return '';
                }

                $withoutNoise = preg_replace(
                    '#<(script|style|noscript|svg|nav|footer|header|aside|form)[^>]*>.*?</\1>#is',
                    ' ',
                    $body
                ) ?? $body;

                $spacedHtml = preg_replace(
                    '#<(br|/p|/div|/li|/tr|/h[1-6]|/a|/td|/th|/section|/article)[^>]*>#i',
                    ' $0 ',
                    $withoutNoise
                ) ?? $withoutNoise;

                $plain = html_entity_decode(strip_tags($spacedHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                // Remove replacement chars / binary control chars if any slipped through
                $cleanText = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{FFFD}]+/u', ' ', $plain) ?? $plain;
                $normalized = trim(preg_replace('/\s+/u', ' ', $cleanText) ?? $cleanText);

                return mb_substr($normalized, 0, 600);
            } catch (Throwable) {
                return '';
            }
        });
    }


    /**
     * initializes the content processing pipeline for a list of content entries.
     */
    public function InitializeContentPipeline($entries)
    {
        if (empty($entries)) return false;

        // We normalize the input to a collection of IDs for consistent processing
        $ids = ($entries instanceof Collection) ? $entries->pluck('id') : $entries;
        $processed = false;

        // Loop through all entries for serious batch processing initialization
        foreach ($ids as $id) {
            // We call ProcessContentEntry for each individual entry.
            // (We assign a default processor configuration for initialization)
            $content = $this->ProcessContentEntry($id, ['core_content_analysis']);
            if ($content) {
                $processed = true;
            }
        }
        
        return $processed; // Returns true if at least one was initialized
    }
}