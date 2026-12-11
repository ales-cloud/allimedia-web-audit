<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Audit\Audit;
use App\Modules\Audit\AuditRelationships;
use Illuminate\Support\Facades\DB;

final class EntityGraph
{
    /** @return array<string, mixed> */
    public function forAudit(Audit $audit): array
    {
        if (!in_array('aeo', $audit->categories, true)) {
            return ['pages' => []];
        }
        $pages = [];
        foreach (DB::table('audit_pages')->where('audit_id', $audit->id)->orderBy('created_at')->orderBy('id')->limit(25)->get() as $index => $page) {
            $facts = AuditRelationships::facts($page->analysis)['aeo_entities'] ?? [];
            $pages[] = $this->sanitize($facts['graph'] ?? [], $index + 1, (int) ($facts['conflicts'] ?? 0));
        }
        return ['version' => '1', 'pages' => $pages, 'names_stored' => false];
    }

    /** @param array<string, mixed> $graph
     * @return array<string, mixed>
     */
    public function sanitize(array $graph, int $page, int $conflicts = 0): array
    {
        $nodes = $edges = [];
        $types = ['Organization', 'Person', 'LocalBusiness', 'WebSite', 'WebPage', 'Article', 'BlogPosting', 'Product', 'Offer', 'Service', 'FAQPage', 'Question', 'Answer', 'BreadcrumbList'];
        foreach (array_slice(is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [], 0, 200) as $node) {
            if (!is_array($node) || !is_string($node['id'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $node['id'])) {
                continue;
            }
            $nodeTypes = array_values(array_intersect($types, is_array($node['types'] ?? null) ? array_filter($node['types'], 'is_string') : []));
            $nodes[$node['id']] = ['id' => $node['id'], 'types' => $nodeTypes, 'label' => ($nodeTypes[0] ?? 'Entita').' '.(count($nodes) + 1),
                'conflict' => ($node['conflict'] ?? false) === true, 'declared' => true, 'isolated' => true];
        }
        foreach (array_slice(is_array($graph['edges'] ?? null) ? $graph['edges'] : [], 0, 500) as $edge) {
            if (!is_array($edge) || !is_string($edge['source'] ?? null) || !is_string($edge['target'] ?? null)
                || !isset($nodes[$edge['source']]) || !preg_match('/^[a-f0-9]{64}$/D', $edge['target'])
                || !in_array($edge['relation'] ?? '', ['author', 'publisher', 'sameAs', 'mainEntity', 'mainEntityOfPage', 'isPartOf', 'about'], true)) {
                continue;
            }
            if (!isset($nodes[$edge['target']])) {
                if (count($nodes) >= 200) {
                    continue;
                }
                $nodes[$edge['target']] = ['id' => $edge['target'], 'types' => [], 'label' => 'Nedeklarovaná reference '.(count($nodes) + 1), 'conflict' => false, 'declared' => false, 'isolated' => false];
            }
            $nodes[$edge['source']]['isolated'] = $nodes[$edge['target']]['isolated'] = false;
            $edges[] = ['source' => $edge['source'], 'target' => $edge['target'], 'relation' => $edge['relation'], 'local' => ($edge['local'] ?? false) === true];
        }
        return ['number' => $page, 'nodes' => array_values($nodes), 'edges' => $edges, 'conflicts' => max(0, min(10000, $conflicts)),
            'limited' => count(is_array($graph['nodes'] ?? null) ? $graph['nodes'] : []) > 200 || count(is_array($graph['edges'] ?? null) ? $graph['edges'] : []) > 500];
    }
}
