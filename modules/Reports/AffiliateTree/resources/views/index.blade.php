@extends('admin.layouts.app')
@section('title', __('affiliatetree.title'))
@section('content')
<div class="page-header" style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;">
    <h1>{{ __('affiliatetree.title') }}</h1>
    <a href="{{ route('admin.affiliates.index') }}" class="btn btn-default btn-sm">&larr; {{ __('common.actions.back') }}</a>
</div>

<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:20px;">
    <div class="card"><div class="card-body"><div style="font-size:24px;font-weight:600;">{{ $totalAffiliates }}</div><div style="color:#888;font-size:13px;">{{ __('affiliatetree.total_affiliates') }}</div></div></div>
    <div class="card"><div class="card-body"><div style="font-size:24px;font-weight:600;">{{ $totalReferred }}</div><div style="color:#888;font-size:13px;">{{ __('affiliatetree.total_referred') }}</div></div></div>
    <div class="card"><div class="card-body"><div style="font-size:24px;font-weight:600;">{{ count($tree) }}</div><div style="color:#888;font-size:13px;">{{ __('affiliatetree.root_affiliates') }}</div></div></div>
</div>

<div class="card">
    <div class="card-header">{{ __('affiliatetree.referral_tree') }}</div>
    <div class="card-body" style="overflow-x:auto;">
        <div id="affiliate-tree" style="position:relative;">
            @if(count($tree) === 0)
            <div style="text-align:center;color:#999;padding:40px;">{{ __('affiliatetree.no_data') }}</div>
            @else
            <svg id="tree-svg" style="width:100%;height:auto;min-height:400px;display:block;"></svg>
            @endif
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const svg = document.getElementById('tree-svg');
    if (!svg) return;

    const tree = @json($tree);
    const width = svg.parentElement.clientWidth || 900;
    const nodeWidth = 220;
    const nodeHeight = 90;
    const levelGap = 110;
    const siblingGap = 30;

    // Compute layout
    let maxDepth = 0;
    let totalWidth = 0;

    function computeLayout(nodes, depth) {
        maxDepth = Math.max(maxDepth, depth);
        let usedWidth = 0;
        nodes.forEach((node, i) => {
            node.depth = depth;
            node.index = i;
            if (node.children && node.children.length > 0) {
                usedWidth += computeLayout(node.children, depth + 1);
            } else {
                usedWidth += nodeWidth;
            }
            if (i < nodes.length - 1) usedWidth += siblingGap;
        });
        return usedWidth;
    }

    tree.forEach((node, i) => {
        node.depth = 0;
        node.index = i;
    });
    computeLayout(tree, 0);

    const svgHeight = (maxDepth + 1) * (nodeHeight + levelGap) + 60;
    svg.setAttribute('width', width);
    svg.setAttribute('height', Math.max(svgHeight, 400));

    // Clear
    svg.innerHTML = '';

    // Define styles
    const style = document.createElementNS('http://www.w3.org/2000/svg', 'style');
    style.textContent = `
        .node-rect { fill: #ffffff; stroke: #3b82f6; stroke-width: 2; rx: 8; ry: 8; }
        .node-rect.root { stroke: #10b981; stroke-width: 3; }
        .node-title { font-family: system-ui, -apple-system, sans-serif; font-size: 14px; font-weight: 600; fill: #111827; }
        .node-sub { font-family: system-ui, -apple-system, sans-serif; font-size: 12px; fill: #6b7280; }
        .edge { stroke: #9ca3af; stroke-width: 2; fill: none; }
        .edge.root { stroke: #10b981; stroke-width: 3; }
    `;
    svg.appendChild(style);

    // Position nodes recursively
    let xCursor = 40;

    function positionNodes(nodes, depth, startX) {
        let x = startX;
        const y = 40 + depth * (nodeHeight + levelGap);

        nodes.forEach((node, i) => {
            node.x = x + nodeWidth / 2;
            node.y = y;

            // Draw rect
            const rect = document.createElementNS('http://www.w3.org/2000/svg', 'rect');
            rect.setAttribute('x', x);
            rect.setAttribute('y', y);
            rect.setAttribute('width', nodeWidth);
            rect.setAttribute('height', nodeHeight);
            rect.setAttribute('class', node.depth === 0 ? 'node-rect root' : 'node-rect');
            rect.setAttribute('title', node.client ? node.client.first_name + ' ' + node.client.last_name + ' - ' + (node.client.email || '') : 'N/A');
            svg.appendChild(rect);

            // Title text
            const title = document.createElementNS('http://www.w3.org/2000/svg', 'text');
            title.setAttribute('x', x + 12);
            title.setAttribute('y', y + 28);
            title.setAttribute('class', 'node-title');
            title.textContent = node.client ? node.client.first_name + ' ' + node.client.last_name : 'N/A';
            svg.appendChild(title);

            // Sub text (email or code)
            const sub = document.createElementNS('http://www.w3.org/2000/svg', 'text');
            sub.setAttribute('x', x + 12);
            sub.setAttribute('y', y + 48);
            sub.setAttribute('class', 'node-sub');
            sub.textContent = node.client ? (node.client.email || '-') : '-';
            svg.appendChild(sub);

            // Balance if affiliate
            if (node.affiliate) {
                const bal = document.createElementNS('http://www.w3.org/2000/svg', 'text');
                bal.setAttribute('x', x + 12);
                bal.setAttribute('y', y + 66);
                bal.setAttribute('class', 'node-sub');
                bal.textContent = 'Saldo: ' + (parseFloat(node.affiliate.balance || 0)).toFixed(2) + ' €';
                svg.appendChild(bal);
            }

            // Draw edges to children
            if (node.children && node.children.length > 0) {
                const childY = y + nodeHeight + levelGap / 2;
                const midX = node.x;

                // Vertical line from parent
                const vLine = document.createElementNS('http://www.w3.org/2000/svg', 'line');
                vLine.setAttribute('x1', midX);
                vLine.setAttribute('y1', y + nodeHeight);
                vLine.setAttribute('x2', midX);
                vLine.setAttribute('y2', childY);
                vLine.setAttribute('class', node.depth === 0 ? 'edge root' : 'edge');
                svg.appendChild(vLine);

                // Horizontal line
                const firstChild = node.children[0];
                const lastChild = node.children[node.children.length - 1];
                const hLine = document.createElementNS('http://www.w3.org/2000/svg', 'line');
                hLine.setAttribute('x1', firstChild.x);
                hLine.setAttribute('y1', childY);
                hLine.setAttribute('x2', lastChild.x);
                hLine.setAttribute('y2', childY);
                hLine.setAttribute('class', node.depth === 0 ? 'edge root' : 'edge');
                svg.appendChild(hLine);

                // Vertical lines to each child
                node.children.forEach(child => {
                    const cLine = document.createElementNS('http://www.w3.org/2000/svg', 'line');
                    cLine.setAttribute('x1', child.x);
                    cLine.setAttribute('y1', childY);
                    cLine.setAttribute('x2', child.x);
                    cLine.setAttribute('y2', childY + levelGap / 2);
                    cLine.setAttribute('class', node.depth === 0 ? 'edge root' : 'edge');
                    svg.appendChild(cLine);
                });
            }

            x += nodeWidth + siblingGap;
        });

        return x - startX;
    }

    positionNodes(tree, 0, 40);
});
</script>
@endsection
