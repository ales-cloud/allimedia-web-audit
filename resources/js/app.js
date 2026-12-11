import { createIcons, ArrowRight, ShieldCheck, Search, Sparkles, Globe, LockKeyhole, LogOut, Settings, ArrowLeft, Check, AlertCircle, RotateCw, FileText, Mail, Users, Filter, ChevronLeft, ChevronRight, Copy, Save, ZoomIn, ZoomOut, Maximize, Download, Activity, Monitor } from 'lucide';
import { renderEntityGraphs } from './entity-graph';

const renderIcons = () => {
    createIcons({ icons: { ArrowRight, ShieldCheck, Search, Sparkles, Globe, LockKeyhole, LogOut, Settings, ArrowLeft, Check, AlertCircle, RotateCw, FileText, Mail, Users, Filter, ChevronLeft, ChevronRight, Copy, Save, ZoomIn, ZoomOut, Maximize, Download, Activity, Monitor } });
    renderEntityGraphs();
};
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', renderIcons, { once: true });
} else {
    renderIcons();
}
document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-copy-target]');
    if (!button) return;
    const field = document.getElementById(button.dataset.copyTarget);
    const status = button.closest('section').querySelector('[data-copy-status]');
    try {
        await navigator.clipboard.writeText(field.value);
        status.textContent = 'Podklady byly zkopírované.';
    } catch {
        field.focus();
        field.select();
        status.textContent = 'Schránka není dostupná. Podklady jsou označené pro ruční kopírování.';
    }
});
document.addEventListener('change', (event) => {
    if (!event.target.matches('[data-export-template]')) return;
    const selected = event.target.value;
    document.querySelectorAll('input[name="packages[]"]:not(:disabled)').forEach((input) => {
        input.checked = selected === 'complete' || input.value === selected;
    });
});
document.addEventListener('livewire:navigated', renderIcons);
document.addEventListener('change', (event) => {
    if (!event.target.matches('[data-report-filter]')) return;
    const filters = Object.fromEntries([...document.querySelectorAll('[data-report-filter]')].map((input) => [input.dataset.reportFilter, input.value]));
    let visible = 0;
    document.querySelectorAll('[data-report-category]').forEach((section) => {
        section.hidden = filters.category !== 'all' && section.dataset.reportCategory !== filters.category;
        section.querySelectorAll('[data-report-group]').forEach((group) => {
            let count = 0;
            group.querySelectorAll('[data-report-result]').forEach((result) => {
                result.hidden = (filters.status !== 'all' && result.dataset.status !== filters.status) || (filters.severity !== 'all' && result.dataset.severity !== filters.severity);
                if (!result.hidden) count++;
            });
            group.hidden = count === 0;
            if (!section.hidden) visible += count;
        });
    });
    document.querySelector('[data-filter-status]').textContent = visible ? `${visible} zobrazených výsledků v dostupných oblastech. Sdílené kontroly se mohou zobrazit v několika oblastech.` : 'Vybraným filtrům neodpovídá žádný výsledek.';
});
document.addEventListener('livewire:initialized', () => {
    window.Livewire.hook('morphed', renderIcons);
});

document.addEventListener('DOMContentLoaded', () => {
    const progress = document.querySelector('[data-report-status]');
    if (!progress) return;
    let failures = 0;
    const poll = async () => {
        if (document.hidden) return setTimeout(poll, 5000);
        try {
            const response = await fetch(progress.dataset.reportStatus, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            if (response.status === 410) return location.reload();
            if (!response.ok) throw new Error('status');
            const data = await response.json();
            progress.querySelector('[data-status-label]').textContent = data.label;
            progress.querySelector('[data-pages]').textContent = `${data.pages_processed} zpracovaných URL · ${data.pages_discovered} objevených stránek`;
            failures = 0;
            if (data.terminal) return location.reload();
        } catch {
            if (++failures >= 3) {
                progress.querySelector('[data-pages]').textContent = 'Aktualizace průběhu není dostupná. Obnovte stránku později.';
                return;
            }
        }
        setTimeout(poll, 5000);
    };
    setTimeout(poll, 3000);
});
