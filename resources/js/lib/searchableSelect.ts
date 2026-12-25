import { t } from '@/lib/i18n';

type Row = { option: HTMLOptionElement; group: string; text: string; haystack: string; el?: HTMLElement };

const GAP = 4;
const EDGE = 8;
const MAX_HEIGHT = 400;
const MIN_WIDTH = 240;

const normalize = (text: string): string => text.normalize('NFC').toLowerCase().replace(/\s+/g, ' ').trim();

/** Closes the list that is open now; only one is open at a time. */
let closeOpen: ((refocus?: boolean) => void) | null = null;
let openFor: HTMLSelectElement | null = null;

const rowsOf = (select: HTMLSelectElement): Row[] =>
    Array.from(select.options)
        // "— choose —" (empty and disabled) is only a prompt: the select itself shows it.
        .filter((option) => !option.hidden && !(option.disabled && option.value === ''))
        .map((option) => {
            const parent = option.parentElement;
            const group = parent instanceof HTMLOptGroupElement ? parent.label : '';
            const text = option.label.trim();
            return { option, group, text, haystack: normalize(`${group} ${text}`) };
        });

const isDisabled = (option: HTMLOptionElement): boolean => option.matches(':disabled');

const openList = (select: HTMLSelectElement, { query = '', touch = false } = {}): void => {
    closeOpen?.();

    const panel = document.createElement('div');
    panel.setAttribute('popover', 'manual');
    panel.tabIndex = -1;
    panel.className =
        'pointer-events-auto fixed flex-col overflow-hidden rounded-md border border-border bg-popover p-0 text-sm text-popover-foreground shadow-lg outline-none';
    // Inline: must win over the browser's own popover rules and a parent's `space-y-*`.
    Object.assign(panel.style, { display: 'flex', inset: 'auto', margin: '0' });

    const input = document.createElement('input');
    input.type = 'text';
    input.autocomplete = 'off';
    input.spellcheck = false;
    input.value = query;
    input.placeholder = t('common.search');
    // 16px on phones: iOS zooms the page into anything smaller.
    input.className =
        'm-2 h-9 shrink-0 rounded-md border border-input bg-background px-3 text-base outline-none focus:ring-2 focus:ring-ring md:text-sm';

    const list = document.createElement('div');
    list.id = 'searchable-select-list';
    list.className = 'min-h-0 flex-1 overflow-y-auto overscroll-contain p-1';
    list.setAttribute('role', 'listbox');

    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-label', t('common.search'));
    input.setAttribute('aria-expanded', 'true');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', list.id);
    panel.append(input, list);

    let shown: Row[] = [];
    let active = -1;

    const setActive = (index: number, scroll = true): void => {
        shown[active]?.el?.classList.remove('bg-accent', 'text-accent-foreground');
        active = index;
        const el = shown[active]?.el;
        el?.classList.add('bg-accent', 'text-accent-foreground');
        if (el) input.setAttribute('aria-activedescendant', el.id);
        else input.removeAttribute('aria-activedescendant');
        if (scroll) el?.scrollIntoView({ block: 'nearest' });
    };

    /** The next row that can be chosen from `from`, going `step` at a time; stays put at the ends. */
    const move = (from: number, step: 1 | -1): void => {
        for (let i = from; i >= 0 && i < shown.length; i += step) {
            if (!isDisabled(shown[i].option)) return setActive(i);
        }
    };

    const close = (refocus = false): void => {
        if (closeOpen !== close) return;
        closeOpen = null;
        openFor = null;
        window.removeEventListener('scroll', place, true);
        window.removeEventListener('resize', place);
        window.visualViewport?.removeEventListener('resize', place);
        optionsObserver.disconnect();
        pageObserver.disconnect();
        // Before removing: a dialog's focus trap would otherwise jump to its first field.
        if (refocus && !touch && select.isConnected) select.focus({ preventScroll: true });
        panel.remove();
    };

    const choose = (row: Row | undefined): void => {
        if (!row || isDisabled(row.option)) return;
        const changed = row.option.isConnected && !row.option.selected;
        close(true);
        if (!changed) return;
        row.option.selected = true;
        // What the browser sends after a pick: v-model and @change work as with its own list.
        select.dispatchEvent(new Event('input', { bubbles: true }));
        select.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const render = (): void => {
        const words = normalize(input.value).split(' ').filter(Boolean);
        shown = rowsOf(select).filter((row) => words.every((word) => row.haystack.includes(word)));
        list.replaceChildren();

        let group = '';
        shown.forEach((row, index) => {
            if (row.group !== group) {
                group = row.group;
                if (group) {
                    const heading = document.createElement('div');
                    heading.className = 'px-2 pb-1 pt-2 font-semibold';
                    heading.textContent = group;
                    list.append(heading);
                }
            }
            const el = document.createElement('div');
            const chosen = row.option.selected;
            el.id = `searchable-select-option-${index}`;
            el.setAttribute('role', 'option');
            el.setAttribute('aria-selected', String(chosen));
            el.className = `min-h-8 break-words rounded-sm py-1.5 pr-2 ${row.group ? 'pl-5' : 'pl-2'} ${chosen ? 'font-semibold text-primary' : ''}`;
            el.textContent = row.text || '\u00a0';
            if (isDisabled(row.option)) {
                el.setAttribute('aria-disabled', 'true');
                el.classList.add('opacity-50');
            } else {
                el.classList.add('cursor-pointer');
                el.addEventListener('mousemove', () => active !== index && setActive(index, false));
            }
            el.addEventListener('click', () => choose(row));
            row.el = el;
            list.append(el);
        });

        if (!shown.length) {
            const none = document.createElement('div');
            none.className = 'px-2 py-3 text-center text-muted-foreground';
            none.textContent = t('common.no_results');
            list.append(none);
        }

        active = -1;
        const current = words.length ? -1 : shown.findIndex((row) => row.option.selected);
        if (current >= 0) setActive(current);
        else move(0, 1);
    };

    const place = (event?: Event): void => {
        if (event?.target instanceof Node && panel.contains(event.target)) return;
        const rect = select.getBoundingClientRect();
        const view = window.visualViewport;
        const top = view?.offsetTop ?? 0;
        const bottom = top + (view?.height ?? window.innerHeight);
        const below = bottom - rect.bottom - GAP - EDGE;
        const above = rect.top - top - GAP - EDGE;
        const up = below < Math.min(MAX_HEIGHT, 280) && above > below;

        panel.style.maxHeight = `${Math.max(140, Math.min(MAX_HEIGHT, up ? above : below))}px`;
        // Held to the select's edge, above or below.
        panel.style.top = up ? 'auto' : `${rect.bottom + GAP}px`;
        panel.style.bottom = up ? `${window.innerHeight - rect.top + GAP}px` : 'auto';
        // The search box stays next to the select, so it does not move while typing.
        panel.style.flexDirection = up ? 'column-reverse' : 'column';
        const room = document.documentElement.clientWidth - EDGE;
        panel.style.left = `${Math.max(EDGE, Math.min(rect.left, room - panel.offsetWidth))}px`;
    };

    const optionsObserver = new MutationObserver(render);
    // The page moved on (or its dialog closed) while the list was open.
    const pageObserver = new MutationObserver(() => {
        if (!select.isConnected || !panel.isConnected) close();
    });

    // Typing here is not an edit of the form around it.
    ['input', 'change', 'keydown', 'keyup', 'keypress'].forEach((type) => panel.addEventListener(type, (event) => event.stopPropagation()));
    // Keep the focus (and the phone's keyboard) where it is while picking.
    list.addEventListener('mousedown', (event) => event.preventDefault());
    input.addEventListener('input', render);
    panel.addEventListener('keydown', (event) => {
        if (event.isComposing) return;
        if (event.key === 'ArrowDown') move(active + 1, 1);
        else if (event.key === 'ArrowUp') move(active - 1, -1);
        else if (event.key === 'PageDown') move(Math.min(active + 8, shown.length - 1), -1);
        else if (event.key === 'PageUp') move(Math.max(active - 8, 0), 1);
        else if (event.key === 'Enter') choose(shown[active]);
        else if (event.key === 'Escape') close(true);
        else if (event.key === 'Tab') {
            // From the select, so the browser goes on to the field after it.
            close(true);
            return;
        } else return;
        event.preventDefault();
    });

    // Inside the dialog the select is in: its focus trap would take the focus back from anywhere else.
    (select.closest('dialog, [role="dialog"]') ?? document.body).append(panel);
    panel.showPopover();
    closeOpen = close;
    openFor = select;

    render();
    const room = document.documentElement.clientWidth - EDGE * 2;
    const least = Math.min(room, Math.max(MIN_WIDTH, select.offsetWidth));
    panel.style.width = 'max-content';
    // Fixed from here on: filtering must not change it.
    panel.style.width = `${Math.min(room, Math.max(least, Math.min(480, panel.offsetWidth + 16)))}px`;
    place();
    shown[active]?.el?.scrollIntoView({ block: 'nearest' });

    // On a phone the keyboard would cover the list: it opens when the search box is tapped.
    (touch ? panel : input).focus({ preventScroll: true });

    optionsObserver.observe(select, { childList: true, subtree: true, characterData: true });
    pageObserver.observe(document.body, { childList: true, subtree: true });
    window.addEventListener('scroll', place, true);
    window.addEventListener('resize', place);
    window.visualViewport?.addEventListener('resize', place);
};

/** The dropdown an event is on, when it is one this file opens (not a multiple or a listbox). */
const selectAt = (target: EventTarget | null): HTMLSelectElement | null => {
    const select = target instanceof Element ? target.closest('select') : null;
    return select && !select.multiple && select.size <= 1 && !select.matches(':disabled') ? select : null;
};

const toggle = (select: HTMLSelectElement, touch = false): void => {
    if (openFor === select) closeOpen?.(true);
    else openList(select, { touch });
};

/**
 * Every <select> in the app opens a list with a search box instead of the browser's own list.
 * The <select> itself stays: its value, v-model, @change, `required` and look are untouched, so pages
 * just write a normal <select>. A browser without the popover API keeps its own list.
 */
export const installSearchableSelect = (): void => {
    if (!('showPopover' in HTMLElement.prototype)) return;

    document.addEventListener(
        'mousedown',
        (event) => {
            const select = event.button === 0 ? selectAt(event.target) : null;
            if (select) {
                event.preventDefault();
                toggle(select);
            } else if (!(event.target instanceof Element && event.target.closest('[popover]'))) {
                closeOpen?.();
            }
        },
        true,
    );

    // Touch: phones open their own picker on the tap itself, so the tap is taken before that.
    let start: { x: number; y: number } | null = null;
    document.addEventListener(
        'touchstart',
        (event) => {
            start = event.touches.length === 1 ? { x: event.touches[0].clientX, y: event.touches[0].clientY } : null;
        },
        { capture: true, passive: true },
    );
    document.addEventListener(
        'touchend',
        (event) => {
            const select = selectAt(event.target);
            const end = event.changedTouches[0];
            // A finger that moved was scrolling the page.
            if (!select || !start || Math.hypot(end.clientX - start.x, end.clientY - start.y) > 10) return;
            event.preventDefault();
            toggle(select, true);
        },
        { capture: true, passive: false },
    );

    document.addEventListener(
        'keydown',
        (event) => {
            const select = selectAt(event.target);
            if (!select || event.ctrlKey || event.metaKey || event.isComposing) return;
            const opens = [' ', 'ArrowDown', 'ArrowUp', 'F4'].includes(event.key);
            const types = !opens && !event.altKey && event.key.length === 1;
            if (!opens && !types) return;
            event.preventDefault();
            // Typing on a focused dropdown starts the search with that letter.
            openList(select, { query: types ? event.key : '' });
        },
        true,
    );
};
