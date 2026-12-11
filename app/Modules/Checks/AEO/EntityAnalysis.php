<?php

declare(strict_types=1);

namespace App\Modules\Checks\AEO;

use App\Modules\Audit\Data\PageSnapshot;
use DOMXPath;
use League\Uri\BaseUri;
use stdClass;

final class EntityAnalysis
{
    /** @param list<stdClass> $entities
     * @return array<string, mixed>
     */
    public function extract(array $entities, DOMXPath $xpath, PageSnapshot $page): array
    {
        $facts = array_fill_keys(['organization', 'person', 'author', 'publisher', 'dates', 'same_as', 'products', 'offers', 'product_missing', 'product_conflicts', 'product_comparisons', 'breadcrumbs', 'faq_questions', 'faq_duplicates', 'faq_empty', 'conflicts', 'unresolved', 'isolated', 'duplicates', 'contact_comparisons', 'contact_conflicts'], 0);
        $nodes = $edges = $definitions = $questions = [];
        /** @var array<string, array{id: string, types: list<string>, conflict?: bool}> $nodes */
        $allowed = ['Organization', 'Person', 'LocalBusiness', 'WebSite', 'WebPage', 'Article', 'BlogPosting', 'Product', 'Offer', 'Service', 'FAQPage', 'Question', 'Answer', 'BreadcrumbList'];
        $visible = '';
        foreach ($xpath->query('//body//text()[not(ancestor::script or ancestor::style or ancestor::template or ancestor::noscript or ancestor::*[@hidden or @aria-hidden="true"])]') as $text) {
            $visible .= ' '.$text->nodeValue;
        }
        $objectIds = [];
        foreach ($entities as $index => $entity) {
            $objectIds[spl_object_id($entity)] = $this->id($entity->{'@id'} ?? null, $page->url) ?? 'anonymous:'.$index;
        }
        foreach ($entities as $index => $entity) {
            $types = is_array($entity->{'@type'} ?? null) ? $entity->{'@type'} : [$entity->{'@type'} ?? ''];
            $types = array_values(array_intersect($allowed, array_map(static fn ($type): string => is_string($type) ? preg_replace('~^https?://schema\.org/~', '', $type) : '', $types)));
            $id = $this->id($entity->{'@id'} ?? null, $page->url) ?? 'anonymous:'.$index;
            $opaque = $this->opaque($id);
            if (isset($nodes[$opaque])) {
                $facts['duplicates']++;
                foreach (['name', 'sku', 'gtin', 'price', 'priceCurrency'] as $property) {
                    $before = $definitions[$opaque]->{$property} ?? null;
                    $after = $entity->{$property} ?? null;
                    $facts['conflicts'] += is_scalar($before) && is_scalar($after) && (string) $before !== (string) $after ? 1 : 0;
                    if (is_scalar($before) && is_scalar($after) && (string) $before !== (string) $after) {
                        $nodes[$opaque]['conflict'] = true;
                    }
                }
                $nodes[$opaque]['types'] = array_values(array_unique([...$nodes[$opaque]['types'], ...$types]));
            } else {
                $nodes[$opaque] = ['id' => $opaque, 'types' => $types];
                $definitions[$opaque] = $entity;
            }
            foreach (['author', 'publisher', 'mainEntity', 'mainEntityOfPage', 'isPartOf', 'about', 'sameAs'] as $relation) {
                $values = $entity->{$relation} ?? [];
                foreach (is_array($values) ? array_slice($values, 0, 100) : [$values] as $value) {
                    $reference = $value instanceof stdClass ? ($value->{'@id'} ?? null) : $value;
                    $target = $value instanceof stdClass ? ($objectIds[spl_object_id($value)] ?? $this->id($reference, $page->url))
                        : (is_string($reference) && preg_match('~^(?:https?://|/|\#|_:)~i', $reference) ? $this->id($reference, $page->url) : null);
                    if ($target !== null && count($edges) < 1000) {
                        $edges[] = ['source' => $opaque, 'target' => $this->opaque($target), 'relation' => $relation,
                            'local' => str_starts_with($target, '_:') || explode('#', $target)[0] === $page->url];
                    }
                }
            }
            $facts['organization'] += array_intersect($types, ['Organization', 'LocalBusiness']) !== [] ? 1 : 0;
            $facts['person'] += in_array('Person', $types, true) ? 1 : 0;
            foreach (['author', 'publisher', 'sameAs'] as $property) {
                $facts[$property === 'sameAs' ? 'same_as' : $property] += isset($entity->{$property}) ? 1 : 0;
            }
            $facts['dates'] += isset($entity->datePublished) || isset($entity->dateModified) ? 1 : 0;
            foreach (['telephone' => '//a[starts-with(@href,"tel:")]/@href', 'email' => '//a[starts-with(@href,"mailto:")]/@href'] as $property => $query) {
                if (is_string($entity->{$property} ?? null)) {
                    $links = $xpath->query($query);
                    if ($links->length > 0) {
                        $matched = false;
                        foreach ($links as $link) {
                            $value = preg_replace('/^(?:mailto:|tel:)/i', '', $link->nodeValue);
                            $matched = $matched || $this->contact($value, $property) === $this->contact($entity->{$property}, $property);
                        }
                        $facts['contact_comparisons']++;
                        $facts['contact_conflicts'] += !$matched ? 1 : 0;
                    }
                }
            }
            $facts['breadcrumbs'] += in_array('BreadcrumbList', $types, true) ? 1 : 0;
            if (in_array('Product', $types, true)) {
                $facts['products']++;
                foreach (['name', 'description', 'brand', 'sku', 'image', 'offers'] as $property) {
                    $facts['product_missing'] += empty($entity->{$property}) ? 1 : 0;
                }
                $facts['product_gtin'] = ($facts['product_gtin'] ?? 0) + (int) (isset($entity->gtin) || isset($entity->gtin8) || isset($entity->gtin12) || isset($entity->gtin13) || isset($entity->gtin14));
                $facts['product_reviews'] = ($facts['product_reviews'] ?? 0) + (int) (isset($entity->review) || isset($entity->aggregateRating));
                if (is_string($entity->name ?? null) && trim($entity->name) !== '' && $visible !== '') {
                    $facts['product_comparisons']++;
                    $facts['product_conflicts'] += !str_contains(mb_strtolower($visible), mb_strtolower(trim($entity->name))) ? 1 : 0;
                }
            }
            if (in_array('Offer', $types, true)) {
                $facts['offers']++;
                foreach (['price', 'priceCurrency', 'availability'] as $property) {
                    $facts['product_missing'] += !isset($entity->{$property}) || $entity->{$property} === '' ? 1 : 0;
                    $declared = $entity->{$property} ?? null;
                    if (!is_scalar($declared)) {
                        continue;
                    }
                    $candidates = $xpath->query('//*[@itemprop="'.$property.'" and not(self::meta or self::link or @hidden or @aria-hidden="true")]');
                    if ($candidates->length === 1) {
                        $element = $candidates->item(0);
                        assert($element instanceof \DOMElement);
                        $htmlValue = trim($element->getAttribute('content') ?: $element->textContent);
                        $schemaValue = trim((string) $declared);
                        if ($property === 'price') {
                            $htmlValue = str_replace(',', '.', preg_replace('/\s/u', '', $htmlValue));
                            if (!preg_match('/^\d+(?:\.\d+)?$/D', $htmlValue) || !preg_match('/^\d+(?:\.\d+)?$/D', $schemaValue)) {
                                continue;
                            }
                            $htmlValue = $this->decimal($htmlValue);
                            $schemaValue = $this->decimal($schemaValue);
                        } elseif ($property === 'availability' && (!str_starts_with($htmlValue, 'https://schema.org/') || !str_starts_with($schemaValue, 'https://schema.org/'))) {
                            continue;
                        }
                        $facts['product_comparisons']++;
                        $facts['product_conflicts'] += $htmlValue !== $schemaValue ? 1 : 0;
                    }
                }
            }
            if (in_array('Question', $types, true)) {
                $facts['faq_questions']++;
                $question = is_string($entity->name ?? null) ? mb_strtolower(trim($entity->name)) : '';
                $facts['faq_duplicates'] += isset($questions[$question]) ? 1 : 0;
                $questions[$question] = true;
                $answer = $entity->acceptedAnswer ?? null;
                $facts['faq_empty'] += !$answer instanceof stdClass || !is_string($answer->text ?? null) || trim($answer->text) === '' ? 1 : 0;
            }
        }
        $connected = [];
        foreach ($edges as &$edge) {
            $edge['declared'] = isset($nodes[$edge['target']]);
            $facts['unresolved'] += !$edge['declared'] && $edge['local'] && $edge['relation'] !== 'sameAs' ? 1 : 0;
            $connected[$edge['source']] = $connected[$edge['target']] = true;
        }
        unset($edge);
        $facts['isolated'] = count(array_diff_key($nodes, $connected));
        $facts['graph'] = ['version' => '1', 'nodes' => array_values($nodes), 'edges' => $edges];
        return $facts;
    }

    private function opaque(string $value): string
    {
        return hash_hmac('sha256', $value, config('app.key'));
    }

    private function decimal(string $value): string
    {
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        return (ltrim($whole, '0') ?: '0').'.'.rtrim($fraction, '0');
    }

    private function contact(string $value, string $property): string
    {
        $value = mb_strtolower(explode('?', $value)[0]);
        return $property === 'telephone' ? preg_replace('/[\s()+.-]/u', '', $value) : trim($value);
    }

    private function id(mixed $value, string $base): ?string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > 2048) {
            return null;
        }
        if (preg_match('/^_:[A-Za-z0-9][A-Za-z0-9._-]*$/D', $value)) {
            return $value;
        }
        try {
            $resolved = (string) BaseUri::from($base)->resolve($value);
            $uri = \League\Uri\Uri::new($resolved);
            return (new \App\Modules\Security\UrlNormalizer())->normalize($resolved)->value.($uri->getFragment() === null ? '' : '#'.$uri->getFragment());
        } catch (\Throwable) {
            return null;
        }
    }
}
