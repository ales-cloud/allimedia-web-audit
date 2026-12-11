<?php

declare(strict_types=1);

namespace App\Modules\Checks\Shared;

use App\Modules\Audit\Data\PageSnapshot;
use App\Modules\Security\UrlNormalizer;
use DOMElement;
use DOMXPath;
use League\Uri\BaseUri;
use stdClass;

final class StructuredDataAnalysis
{
    private int $visited = 0;

    /** @var list<stdClass> */
    private array $entities = [];

    /** @var list<string> */
    private array $references = [];

    /** @var array<string, int|bool> */
    private array $metrics = [];

    /** @return array<string, int|bool> */
    public function extract(DOMXPath $xpath, PageSnapshot $page): array
    {
        $this->visited = 0;
        $this->entities = $this->references = [];
        $this->metrics = array_fill_keys(['jsonld_scripts', 'jsonld_invalid', 'microdata_items', 'entities', 'supported_entities', 'unknown_types', 'invalid_types', 'missing_properties', 'duplicate_ids', 'invalid_ids', 'references', 'unresolved_local_refs', 'invalid_references', 'same_as', 'invalid_same_as', 'urls', 'invalid_urls', 'different_page_urls', 'html_conflicts'], 0);
        $this->metrics += ['limited' => false, 'jsonld_limited' => false, 'microdata_limited' => false, 'rdfa_present' => $xpath->query('//*[@typeof or @vocab]')->length > 0];
        $bytes = 0;
        foreach ($xpath->query('//script[translate(@type,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="application/ld+json"]') as $script) {
            $this->metrics['jsonld_scripts']++;
            $bytes += strlen($script->textContent);
            if ($this->metrics['jsonld_scripts'] > 20 || $bytes > 262144) {
                $this->metrics['limited'] = $this->metrics['jsonld_limited'] = true;
                break;
            }
            try {
                $value = json_decode($script->textContent, false, 32, JSON_THROW_ON_ERROR);
                if (!$value instanceof stdClass && !is_array($value)) {
                    $this->metrics['jsonld_invalid']++;
                    continue;
                }
                $this->walk($value, false);
            } catch (\JsonException $exception) {
                if ($exception->getCode() === JSON_ERROR_DEPTH) {
                    $this->metrics['limited'] = $this->metrics['jsonld_limited'] = true;
                } else {
                    $this->metrics['jsonld_invalid']++;
                }
            }
        }
        $this->microdata($xpath);
        $ids = [];
        $merged = [];
        foreach ($this->entities as $entity) {
            if (isset($entity->{'@id'})) {
                $id = $this->identifier($entity->{'@id'}, $page->url);
                if ($id === null) {
                    $this->metrics['invalid_ids']++;
                } else {
                    $this->metrics['duplicate_ids'] += isset($ids[$id]) ? 1 : 0;
                    $ids[$id] = true;
                    if (isset($merged[$id])) {
                        foreach ((array) $entity as $key => $value) {
                            if ($key === '@id') {
                                continue;
                            }
                            $previous = $merged[$id]->{$key} ?? [];
                            $merged[$id]->{$key} = [...(is_array($previous) ? $previous : [$previous]), ...(is_array($value) ? $value : [$value])];
                        }
                        continue;
                    }
                    $merged[$id] = clone $entity;
                    continue;
                }
            }
            $this->analyze($entity, $xpath, $page);
        }
        foreach ($merged as $entity) {
            $this->analyze($entity, $xpath, $page);
        }
        foreach ($this->references as $reference) {
            $this->metrics['references']++;
            $id = $this->identifier($reference, $page->url);
            if ($id === null) {
                $this->metrics['invalid_references']++;
            } elseif ((str_starts_with($reference, '#') || str_starts_with($reference, '_:')) && !isset($ids[$id])) {
                $this->metrics['unresolved_local_refs']++;
            }
        }
        $this->metrics['entities'] = count($this->entities);
        // Do uložené analýzy nesmějí proniknout názvy, ceny, identifikátory ani osobní údaje.
        return $this->metrics;
    }

    /** @return array<string, mixed> */
    public function aeo(DOMXPath $xpath, PageSnapshot $page): array
    {
        return (new \App\Modules\Checks\AEO\EntityAnalysis())->extract($this->entities, $xpath, $page);
    }

    private function walk(mixed $value, bool $schema, int $depth = 0): void
    {
        if (++$this->visited > 4000 || $depth > 24 || count($this->entities) >= 200) {
            $this->metrics['limited'] = $this->metrics['jsonld_limited'] = true;
            return;
        }
        if (is_array($value)) {
            foreach (array_slice($value, 0, 200) as $child) {
                $this->walk($child, $schema, $depth + 1);
            }
            if (count($value) > 200) {
                $this->metrics['limited'] = $this->metrics['jsonld_limited'] = true;
            }
            return;
        }
        if (!$value instanceof stdClass) {
            return;
        }
        if (property_exists($value, '@context')) {
            $schema = is_string($value->{'@context'}) && in_array(rtrim($value->{'@context'}, '/'), ['https://schema.org', 'http://schema.org'], true);
            if (!$schema) {
                $this->metrics['limited'] = $this->metrics['jsonld_limited'] = true;
            }
        }
        foreach (array_keys((array) $value) as $key) {
            if (str_starts_with($key, '@') && !in_array($key, ['@context', '@type', '@id', '@graph'], true)) {
                $this->metrics['limited'] = $this->metrics['jsonld_limited'] = true;
            }
        }
        if (isset($value->{'@type'})) {
            if ($schema) {
                $this->entities[] = $value;
            } else {
                $this->metrics['limited'] = $this->metrics['jsonld_limited'] = true;
            }
        } elseif (isset($value->{'@id'}) && count(array_diff(array_keys((array) $value), ['@id', '@context'])) > 0 && $schema) {
            $value->{'@type'} = [];
            $this->entities[] = $value;
        } elseif (isset($value->{'@id'})) {
            if (is_string($value->{'@id'})) {
                $this->references[] = $value->{'@id'};
            } else {
                $this->metrics['invalid_references']++;
            }
        }
        $properties = (array) $value;
        if (count($properties) > 100) {
            $this->metrics['limited'] = $this->metrics['jsonld_limited'] = true;
        }
        foreach (array_slice($properties, 0, 100, true) as $key => $child) {
            if (!in_array($key, ['@context', '@type', '@id'], true) && (is_array($child) || $child instanceof stdClass)) {
                $this->walk($child, $schema, $depth + 1);
            }
        }
    }

    private function microdata(DOMXPath $xpath): void
    {
        foreach ($xpath->query('//*[@itemscope]') as $index => $item) {
            if ($index >= 200) {
                $this->metrics['limited'] = $this->metrics['microdata_limited'] = true;
                break;
            }
            assert($item instanceof DOMElement);
            $this->metrics['microdata_items']++;
            $types = preg_split('/\s+/', trim($item->getAttribute('itemtype')), -1, PREG_SPLIT_NO_EMPTY);
            if ($types === []) {
                continue;
            }
            if ($item->hasAttribute('itemref')) {
                // Sdílené vlastnosti itemref zatím nejsou podporované, nikdy se nedereferencují.
                $this->metrics['limited'] = $this->metrics['microdata_limited'] = true;
            }
            $schemaTypes = [];
            foreach ($types as $type) {
                if (preg_match('~^https?://schema\.org/([A-Za-z][A-Za-z0-9]*)$~D', $type, $match)) {
                    $schemaTypes[] = $match[1];
                } else {
                    $this->metrics['limited'] = $this->metrics['microdata_limited'] = true;
                }
            }
            if ($schemaTypes === []) {
                continue;
            }
            $entity = (object) ['@type' => $schemaTypes];
            if ($item->hasAttribute('itemid')) {
                $entity->{'@id'} = $item->getAttribute('itemid');
            }
            $queue = iterator_to_array($item->childNodes);
            $seen = 0;
            while ($queue !== []) {
                $node = array_pop($queue);
                if (++$seen > 2000) {
                    $this->metrics['limited'] = $this->metrics['microdata_limited'] = true;
                    break;
                }
                if (!$node instanceof DOMElement) {
                    continue;
                }
                $value = $node->hasAttribute('itemscope') ? (object) ['nested' => true] : $this->microValue($node);
                foreach (preg_split('/\s+/', trim($node->getAttribute('itemprop')), -1, PREG_SPLIT_NO_EMPTY) as $property) {
                    if (preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $property)) {
                        $entity->{$property} ??= [];
                        $entity->{$property}[] = $value;
                    } else {
                        $this->metrics['limited'] = $this->metrics['microdata_limited'] = true;
                    }
                }
                if (!$node->hasAttribute('itemscope')) {
                    foreach ($node->childNodes as $child) {
                        $queue[] = $child;
                    }
                }
            }
            if (count($this->entities) >= 200) {
                $this->metrics['limited'] = $this->metrics['microdata_limited'] = true;
                break;
            }
            $this->entities[] = $entity;
        }
    }

    private function microValue(DOMElement $node): string
    {
        $attribute = match (strtolower($node->tagName)) {
            'meta' => 'content', 'audio', 'embed', 'iframe', 'img', 'source', 'track', 'video' => 'src',
            'a', 'area', 'link' => 'href', 'object' => 'data', 'data', 'meter' => 'value',
            'time' => $node->hasAttribute('datetime') ? 'datetime' : null, default => null,
        };
        return mb_substr(trim($attribute === null ? $node->textContent : $node->getAttribute($attribute)), 0, 2048);
    }

    private function analyze(stdClass $entity, DOMXPath $xpath, PageSnapshot $page): void
    {
        $profiles = config('structured_data.profiles');
        $types = is_array($entity->{'@type'}) ? $entity->{'@type'} : [$entity->{'@type'}];
        $supported = false;
        foreach ($types as $type) {
            $type = is_string($type) ? preg_replace('~^https?://schema\.org/~', '', $type) : '';
            if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $type)) {
                try {
                    \League\Uri\Uri::new($type);
                    $this->metrics['unknown_types']++;
                    continue;
                } catch (\Throwable) {
                    // Neplatný tvar IRI se vyhodnotí stejně jako jiné neplatné typy.
                }
            }
            if (!preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $type)) {
                $this->metrics['invalid_types']++;
                continue;
            }
            if (!isset($profiles[$type])) {
                $this->metrics['unknown_types']++;
                continue;
            }
            $supported = true;
            foreach ($profiles[$type] as $property) {
                $value = $entity->{$property} ?? null;
                $this->metrics['missing_properties'] += $value === null || $value === '' || $value === [] ? 1 : 0;
            }
            if ($type === 'WebPage' && isset($entity->inLanguage)) {
                $id = $this->identifier($entity->{'@id'} ?? (is_string($entity->url ?? null) ? $entity->url : null), $page->url);
                $primary = explode('#', $id ?? '')[0] === $page->url;
                $root = $xpath->query('//html')->item(0);
                $htmlLang = $root instanceof DOMElement ? $root->getAttribute('lang') : '';
                $language = is_array($entity->inLanguage) ? ($entity->inLanguage[0] ?? null) : $entity->inLanguage;
                if ($primary && is_string($language) && preg_match('/^[a-z]{2,3}(?:-|$)/i', $language) && preg_match('/^[a-z]{2,3}(?:-|$)/i', $htmlLang)) {
                    $this->metrics['html_conflicts'] += strtolower(explode('-', $htmlLang)[0]) !== strtolower(explode('-', $language)[0]) ? 1 : 0;
                }
            }
        }
        $this->metrics['supported_entities'] += $supported ? 1 : 0;
        foreach (['sameAs', 'url'] as $property) {
            if (!isset($entity->{$property})) {
                continue;
            }
            $values = is_array($entity->{$property}) ? $entity->{$property} : [$entity->{$property}];
            foreach ($values as $value) {
                $countKey = $property === 'sameAs' ? 'same_as' : 'urls';
                $invalidKey = $property === 'sameAs' ? 'invalid_same_as' : 'invalid_urls';
                $this->metrics[$countKey]++;
                $reference = $value instanceof stdClass ? ($value->{'@id'} ?? null) : $value;
                try {
                    if (!is_string($reference) || trim($reference) === '' || ($property === 'sameAs' && !preg_match('~^https?://~i', $reference))) {
                        throw new \InvalidArgumentException();
                    }
                    $url = (new UrlNormalizer())->normalize((string) BaseUri::from($page->url)->resolve($reference));
                    if ($property === 'url' && in_array('WebPage', $types, true) && $url->value !== $page->url) {
                        $this->metrics['different_page_urls']++;
                    }
                } catch (\Throwable) {
                    $this->metrics[$invalidKey]++;
                }
            }
        }
    }

    private function identifier(mixed $id, string $base): ?string
    {
        if (!is_string($id) || $id === '' || strlen($id) > 2048) {
            return null;
        }
        if (preg_match('/^_:[A-Za-z0-9][A-Za-z0-9._-]*$/D', $id)) {
            return $id;
        }
        try {
            $resolved = (string) BaseUri::from($base)->resolve($id);
            $normalized = (new UrlNormalizer())->normalize($resolved)->value;
            $fragment = \League\Uri\Uri::new($resolved)->getFragment();
            return $normalized.($fragment === null ? '' : '#'.$fragment);
        } catch (\Throwable) {
            return null;
        }
    }
}
