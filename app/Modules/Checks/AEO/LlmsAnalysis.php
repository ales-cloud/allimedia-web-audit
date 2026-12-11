<?php

declare(strict_types=1);

namespace App\Modules\Checks\AEO;

use App\Modules\Crawling\Data\FetchResult;
use App\Modules\Security\UrlNormalizer;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\MarkdownParser;
use League\Uri\BaseUri;

final class LlmsAnalysis
{
    /** @return array<string, int|bool> */
    public function extract(FetchResult $response): array
    {
        $facts = ['observed' => $response->httpStatus !== null, 'status' => $response->httpStatus ?? 0,
            'available' => $response->errorCode === null && $response->httpStatus === 200,
            'mime_valid' => in_array($response->contentType, ['text/plain', 'text/markdown', 'text/x-markdown'], true),
            'title' => 0, 'description' => 0, 'sections' => 0, 'links' => 0, 'duplicates' => 0, 'invalid_links' => 0, 'relative_links' => 0, 'absolute_links' => 0, 'external_links' => 0, 'limited' => false];
        if (!$facts['available']) {
            return $facts;
        }
        if (strlen($response->html) > 131072 || !mb_check_encoding($response->html, 'UTF-8') || str_contains($response->html, "\0")) {
            return [...$facts, 'limited' => true];
        }
        $environment = new Environment(['max_nesting_level' => 24]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $document = (new MarkdownParser($environment))->parse($response->html);
        $walker = $document->walker();
        $targets = [];
        $seen = 0;
        $intro = true;
        while ($event = $walker->next()) {
            if (!$event->isEntering()) {
                continue;
            }
            if (++$seen > 4000) {
                $facts['limited'] = true;
                break;
            }
            $node = $event->getNode();
            if ($node instanceof Heading) {
                $facts[$node->getLevel() === 1 ? 'title' : 'sections'] += $this->hasText($node) ? 1 : 0;
                if ($node->getLevel() > 1) {
                    $intro = false;
                }
            }
            if ($intro && $node instanceof Paragraph && ($node->parent() === $document || $node->parent() instanceof BlockQuote) && $this->hasText($node)) {
                $facts['description']++;
            }
            if ($node instanceof Link) {
                $facts['links']++;
                $reference = $node->getUrl();
                $absolute = (bool) preg_match('~^https?://~i', $reference);
                $facts[$absolute ? 'absolute_links' : 'relative_links']++;
                try {
                    if ($reference === '' || strlen($reference) > 2048) {
                        throw new \InvalidArgumentException();
                    }
                    $url = (new UrlNormalizer())->normalize((string) BaseUri::from($response->finalUrl)->resolve($reference));
                    $facts['external_links'] += $url->host !== (new UrlNormalizer())->normalize($response->finalUrl)->host ? 1 : 0;
                    $facts['duplicates'] += isset($targets[$url->value]) ? 1 : 0;
                    $targets[$url->value] = true;
                } catch (\Throwable) {
                    $facts['invalid_links']++;
                }
            }
        }
        return $facts;
    }

    private function hasText(\League\CommonMark\Node\Node $node): bool
    {
        foreach ($node->children() as $child) {
            if ($child instanceof Text && trim($child->getLiteral()) !== '') {
                return true;
            }
            if ($this->hasText($child)) {
                return true;
            }
        }
        return false;
    }
}
