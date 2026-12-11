import cytoscape from 'cytoscape';

export function renderEntityGraphs() {
    document.querySelectorAll('[data-entity-graph]:not([data-entity-ready])').forEach((root) => {
        root.dataset.entityReady = 'true';
        const data = JSON.parse(root.querySelector('[data-entity-payload]').textContent);
        const pageSelect = root.querySelector('[data-entity-page]');
        const selection = root.querySelector('[data-entity-selection]');
        const detail = root.querySelector('[data-entity-detail]');
        const canvas = root.querySelector('[data-entity-canvas]');
        const palette = getComputedStyle(document.documentElement);
        const brand = palette.getPropertyValue('--color-brand').trim();
        const dark = palette.getPropertyValue('--color-brand-dark').trim();
        let graph;
        const choose = (id) => {
            const node = graph.getElementById(id);
            if (node.empty()) return;
            graph.elements().unselect();
            node.select();
            graph.center(node);
            selection.value = id;
            const relations = node.connectedEdges().map((edge) => `${edge.source().data('label')} → ${edge.data('relation')} → ${edge.target().data('label')}`);
            detail.textContent = `${node.data('label')}. ${node.data('isolated') ? 'Izolovaná entita.' : 'Propojená entita.'} ${node.data('conflict') ? 'Konflikt deklarací.' : ''} ${relations.join('; ')}`;
        };
        const load = () => {
            graph?.destroy();
            const page = data.pages[Number(pageSelect.value)] ?? { nodes: [], edges: [] };
            selection.replaceChildren(...page.nodes.map((node) => new Option(node.label, node.id)));
            graph = cytoscape({ container: canvas,
                elements: [...page.nodes.map((node) => ({ data: { ...node, type: node.types[0] ?? 'Reference' } })), ...page.edges.map((edge, index) => ({ data: { ...edge, id: `edge-${index}` } }))],
                layout: { name: 'grid', padding: 40, nodeDimensionsIncludeLabels: true }, minZoom: 0.15, maxZoom: 3,
                style: [
                    { selector: 'node', style: { label: 'data(label)', 'background-color': brand, color: '#18181b', 'font-size': 12, width: 32, height: 32, 'text-valign': 'bottom', 'text-margin-y': 6 } },
                    { selector: 'node[type="Person"]', style: { shape: 'ellipse', 'background-color': '#e4e4e7' } },
                    { selector: 'node[type="Product"],node[type="Service"]', style: { shape: 'diamond', 'background-color': '#a5f3fc' } },
                    { selector: 'node[type="WebPage"],node[type="WebSite"],node[type="Article"]', style: { shape: 'rectangle', 'background-color': '#d4d4d8' } },
                    { selector: 'node[?isolated]', style: { 'border-width': 2, 'border-color': '#71717a', 'border-style': 'dashed' } },
                    { selector: 'node[?conflict]', style: { 'border-width': 4, 'border-color': '#be123c' } },
                    { selector: 'node:selected', style: { 'border-width': 3, 'border-color': dark } },
                    { selector: 'edge', style: { width: 1.5, 'line-color': '#71717a', 'target-arrow-color': '#71717a', 'target-arrow-shape': 'triangle', 'curve-style': 'bezier' } },
                ],
            });
            graph.on('tap', 'node', (event) => choose(event.target.id()));
            detail.textContent = page.nodes.length ? 'Vyberte entitu pro její uložené vztahy.' : 'Pro tuto stránku nejsou uložené entity.';
        };
        pageSelect.addEventListener('change', load);
        selection.addEventListener('change', () => choose(selection.value));
        root.querySelectorAll('[data-entity-tool]').forEach((button) => button.addEventListener('click', () => {
            if (button.dataset.entityTool === 'fit') graph.fit(undefined, 40);
            else graph.zoom({ level: Math.max(0.15, Math.min(3, graph.zoom() * (button.dataset.entityTool === 'zoom-in' ? 1.25 : 0.8))), renderedPosition: { x: canvas.clientWidth / 2, y: canvas.clientHeight / 2 } });
        }));
        load();
    });
}
