// Behaviour lives here, wired by data attributes, so the views carry no inline handlers.
// Alpine is not imported: Livewire 3 bundles and starts its own copy.

// Icons: the self-hosted subset font normally loads at once. If it never does (blocked, offline), hide the ligature names
// rather than print them as words (html.pg-noicons, see programme.css).
if (document.fonts?.load) {
    document.fonts.load('20px "Material Symbols Rounded"', 'search').then((faces) => {
        if (!faces.length) document.documentElement.classList.add('pg-noicons');
    }).catch(() => document.documentElement.classList.add('pg-noicons'));
}

// Menus inside pages (report filters and the like): <details class="pg-menu"> close on an outside click or Escape.
const MENUS = 'details.pg-menu[open], details.pg-tpl-more[open]';
document.addEventListener('click', (event) => {
    document.querySelectorAll(MENUS).forEach((menu) => {
        if (!menu.contains(event.target)) menu.removeAttribute('open');
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        document.querySelectorAll(MENUS).forEach((menu) => {
            const hadFocus = menu.contains(document.activeElement);
            menu.removeAttribute('open');
            if (hadFocus) menu.querySelector('summary')?.focus(); // focus returns to the menu's own button
        });
    }
});

// Something is being saved (EA-6, U-01): any Livewire round trip that takes longer than 300 ms marks its component
// busy (aria-busy) and shows one thin line under the top bar, so a slow save never looks like nothing happened.
// One authored signal for every screen; reduced motion gets a still line.
const hookBusy = () => window.Livewire.hook('commit', ({ component, respond, fail }) => {
    const root = component.el;
    const timer = setTimeout(() => {
        root?.setAttribute('aria-busy', 'true');
        document.documentElement.classList.add('pg-is-busy');
    }, 300);
    const done = () => {
        clearTimeout(timer);
        root?.removeAttribute('aria-busy');
        if (!document.querySelector('[wire\\:id][aria-busy="true"]')) document.documentElement.classList.remove('pg-is-busy');
    };
    respond(done);
    fail(done);
});
if (window.Livewire) hookBusy(); else document.addEventListener('livewire:init', hookBusy);

// Focus handoff (EA-8, A-01/A-04): a view or the server says `pg-focus` with an element id (Alpine $dispatch, or Livewire's
// $this->dispatch) and focus goes there once it exists. A confirm that swaps a button for a prompt would otherwise drop
// focus to the page; the moved card's select would lose it when the board re-renders. Gives up after about 2 seconds.
// Once focus has landed it is only put back if a re-render dropped it to the page: focus the person has since moved to
// another control (Tab, a shortcut, the notification bell) stays where they put it.
const focusWhenThere = (id) => {
    let tries = 0;
    let landed = false;
    const go = () => {
        const el = id ? document.getElementById(id) : null;
        const active = document.activeElement;
        if (landed && active && active !== document.body && active !== el) return;
        if (el && !el.disabled) {
            el.focus();
            if (document.activeElement === el) {
                landed = true;
                if (tries > 1) return;
            }
        }
        if (++tries < 40) setTimeout(go, 50);
    };
    requestAnimationFrame(go);
};
window.addEventListener('pg-focus', (event) => focusWhenThere(event.detail?.id));

// The notification bell (a Livewire component around dot-ui's panel bell): a re-render (mark as read) rewrites the panel's
// attributes, which would close it under the person's finger. Remember that it is open and put the open attributes back.
let bellOpen = false;
document.addEventListener('dot:menu-open', (event) => { if (event.target.closest?.('[data-dh-bell]')) bellOpen = true; });
document.addEventListener('dot:menu-close', (event) => { if (event.target.closest?.('[data-dh-bell]')) bellOpen = false; });
const hookBell = () => window.Livewire.hook('morphed', ({ el, component }) => {
    if (component.name !== 'notification-bell' || !bellOpen) return;
    const root = el.querySelector('[data-dh-bell]');
    if (!root) return;
    root.setAttribute('data-open', '');
    root.querySelector('[data-dh-menu-panel]')?.removeAttribute('hidden');
    root.querySelector('[data-dh-menu-trigger]')?.setAttribute('aria-expanded', 'true');
});
if (window.Livewire) hookBell(); else document.addEventListener('livewire:init', hookBell);
// Escape closes the bell and puts focus back on its button, wherever focus had got to. The panel's list is re-rendered by
// Livewire when it opens (and on a poll), which can drop focus to the page; the keyboard user must not lose their place.
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || !bellOpen) return;
    const trigger = document.querySelector('[data-dh-bell] [data-dh-menu-trigger]');
    if (!trigger) return;
    const back = () => { if (document.activeElement !== trigger) trigger.focus(); };
    requestAnimationFrame(() => { back(); setTimeout(back, 150); });
});

// Timeline bars (projects/schedule): drag the bar to move a task, drag its end to change the due
// date; arrow keys move by a day, Shift and arrow changes the due date. The server checks and saves.
const addDays = (iso, days) => {
    const d = new Date(iso + 'T00:00:00Z');
    d.setUTCDate(d.getUTCDate() + days);
    return d.toISOString().slice(0, 10);
};
window.pgBar = ({ id, start, due, ppd, width, editable }) => ({
    mode: null,
    x0: 0,
    dx: 0,
    down(event, mode) {
        if (!editable || event.button !== 0) return;
        event.preventDefault();
        this.mode = mode;
        this.x0 = event.clientX;
        event.currentTarget.setPointerCapture?.(event.pointerId);
    },
    move(event) {
        if (this.mode) this.dx = event.clientX - this.x0;
    },
    up() {
        if (!this.mode) return;
        const days = Math.round(this.dx / ppd);
        const mode = this.mode;
        this.mode = null;
        this.dx = 0;
        if (days !== 0) this.commit(mode, days);
    },
    key(event) {
        if (!editable || (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight')) return;
        event.preventDefault();
        this.commit(event.shiftKey ? 'end' : 'move', event.key === 'ArrowLeft' ? -1 : 1);
    },
    // The bar is keyed on its dates, so the server's answer replaces it: give focus back to the new one.
    commit(mode, days) {
        const s = mode === 'move' ? addDays(start, days) : start;
        const focused = document.activeElement === this.$el;
        this.$wire.reschedule(id, s, addDays(due, days)).then(() => {
            if (focused) requestAnimationFrame(() => document.querySelector(`[data-bar="${id}"]`)?.focus());
        });
    },
    // An object, not a string: Alpine merges objects into the inline left and width, a string replaces them.
    shift() {
        return {
            transform: this.mode === 'move' ? `translateX(${this.dx}px)` : '',
            width: this.mode === 'end' ? `${Math.max(ppd, width + this.dx)}px` : `${width}px`,
        };
    },
});

// Calendar (projects/calendar): drag an open task to another day, or focus it and use the arrow keys (a day left or
// right, a week up or down). The component moves it with its length kept; the server checks and saves.
const calendarComponent = (el) => window.Livewire?.find(el.closest('[wire\\:id]')?.getAttribute('wire:id'));
const moveCalendarTask = (chip, date) => {
    const id = chip.dataset.calTask;
    calendarComponent(chip)?.call('moveTask', Number(id), date).then(() => {
        requestAnimationFrame(() => document.querySelector(`[data-cal-task="${id}"]`)?.focus());
    });
};
document.addEventListener('dragstart', (event) => {
    const chip = event.target.closest?.('[data-cal-task]');
    if (!chip) return;
    event.dataTransfer.setData('text/plain', chip.dataset.calTask);
    event.dataTransfer.effectAllowed = 'move';
    chip.classList.add('dragging');
});
document.addEventListener('dragend', (event) => {
    event.target.closest?.('[data-cal-task]')?.classList.remove('dragging');
    document.querySelectorAll('[data-cal-day].drop').forEach((d) => d.classList.remove('drop'));
});
document.addEventListener('dragover', (event) => {
    const day = event.target.closest?.('[data-cal-day]');
    if (!day || !document.querySelector('[data-cal-task].dragging')) return;
    event.preventDefault();
    document.querySelectorAll('[data-cal-day].drop').forEach((d) => d !== day && d.classList.remove('drop'));
    day.classList.add('drop');
});
document.addEventListener('drop', (event) => {
    const day = event.target.closest?.('[data-cal-day]');
    const chip = document.querySelector('[data-cal-task].dragging');
    if (!day || !chip) return;
    event.preventDefault();
    day.classList.remove('drop');
    if (day.dataset.calDay !== chip.dataset.due) moveCalendarTask(chip, day.dataset.calDay);
});
document.addEventListener('keydown', (event) => {
    const chip = event.target.closest?.('[data-cal-task]');
    const step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[event.key];
    if (!chip || step === undefined || event.altKey || event.metaKey || event.ctrlKey) return;
    event.preventDefault();
    moveCalendarTask(chip, addDays(chip.dataset.due, step));
});

// Command palette (layouts/app): Ctrl or Cmd and K, or the search button. Arrow keys move through the results, Enter
// opens the one marked; the native dialog keeps focus inside and closes on Escape.
const palette = () => document.querySelector('dialog[data-cmd]');
const paletteItems = () => [...(palette()?.querySelectorAll('[data-cmd-item]') ?? [])];
let paletteActive = 0;
const markPaletteItem = (index) => {
    const items = paletteItems();
    const input = palette()?.querySelector('[data-cmd-input]');
    paletteActive = items.length ? (index + items.length) % items.length : 0;
    items.forEach((item, i) => {
        item.id = `cmd-opt-${i}`;
        item.setAttribute('aria-selected', i === paletteActive ? 'true' : 'false');
    });
    if (input) items.length ? input.setAttribute('aria-activedescendant', `cmd-opt-${paletteActive}`) : input.removeAttribute('aria-activedescendant');
    items[paletteActive]?.scrollIntoView({ block: 'nearest' });
};
const openPalette = () => {
    const dialog = palette();
    if (!dialog || dialog.open) return;
    dialog.showModal();
    // The first opening asks the component for its results; until then pages carry none.
    const id = dialog.querySelector('[wire\\:id]')?.getAttribute('wire:id');
    const component = id ? window.Livewire?.find(id) : null;
    if (component && !component.get('open')) component.set('open', true);
    const input = dialog.querySelector('[data-cmd-input]');
    input?.focus();
    input?.select();
    markPaletteItem(0);
};
if (/Mac|iPhone|iPad/.test(navigator.platform)) {
    document.querySelectorAll('[data-cmd-key], [data-pg-search] .dsr-kbd').forEach((k) => { k.textContent = '⌘ K'; });
}
document.addEventListener('click', (event) => {
    // A click on the backdrop (the dialog itself, outside its body) closes it.
    if (event.target === palette()) palette().close();
});
document.addEventListener('keydown', (event) => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        palette()?.open ? palette().close() : openPalette();
        return;
    }
    if (!palette()?.open) return;
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        markPaletteItem(paletteActive + (event.key === 'ArrowDown' ? 1 : -1));
    } else if (event.key === 'Enter' && event.target.matches('[data-cmd-input]')) {
        event.preventDefault();
        paletteItems()[paletteActive]?.click();
    }
});
// New results after each round trip: mark the first again.
// Livewire may already be loaded when this module runs, or start after it: hook in either way.
const hookPalette = () => window.Livewire.hook('commit', ({ component, succeed }) => {
    if (component.name !== 'command-palette') return;
    succeed(() => requestAnimationFrame(() => markPaletteItem(0)));
});
if (window.Livewire) hookPalette(); else document.addEventListener('livewire:init', hookPalette);

// The projects dashboard loads its own small chunk, and only on that page.
if (document.querySelector('[data-pgd]')) import('./dashboard.js');

// A form error must be heard, tied to its field, and reached (EA-8d, N-A1). Most `.pg-error` paragraphs are rendered by Livewire
// after a round trip, so this watches the page instead of changing 170 views: each new error gets role=alert, its field gets
// aria-invalid and aria-describedby, and when focus would otherwise be lost to the page body it moves to the first field in error.
(() => {
    let seq = 0;
    const fieldFor = (error) => {
        const own = error.dataset.for ? document.getElementById(error.dataset.for) : null;
        if (own) return own;
        const prev = error.previousElementSibling;
        if (prev && prev.matches('input,select,textarea')) return prev;
        return error.parentElement ? error.parentElement.querySelector('input:not([type=hidden]),select,textarea') : null;
    };
    const annotate = () => {
        document.querySelectorAll('[data-pg-invalid]').forEach((el) => {
            el.removeAttribute('aria-invalid');
            el.removeAttribute('aria-describedby');
            el.removeAttribute('data-pg-invalid');
        });
        let first = null;
        document.querySelectorAll('.pg-error').forEach((error) => {
            if (!error.hasAttribute('role')) error.setAttribute('role', 'alert');
            if (!error.id) error.id = 'pg-error-' + (++seq);
            const field = fieldFor(error);
            if (field) {
                field.setAttribute('aria-invalid', 'true');
                field.setAttribute('aria-describedby', error.id);
                field.setAttribute('data-pg-invalid', '');
                first = first || field;
            }
        });
        return first;
    };
    let known = 0;
    let queued = false;
    new MutationObserver(() => {
        if (queued) return;
        queued = true;
        requestAnimationFrame(() => {
            queued = false;
            const first = annotate();
            const count = document.querySelectorAll('.pg-error').length;
            if (first && count > known && (!document.activeElement || document.activeElement === document.body)) first.focus();
            known = count;
        });
    }).observe(document.body, { childList: true, subtree: true });
    annotate();
})();
