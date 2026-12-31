const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('node:test');

const source = fs.readFileSync(path.join(
    __dirname,
    '../../resources/views/filament/components/sidebar-accordion.blade.php',
), 'utf8').match(/<script data-asovec-sidebar-accordion>([\s\S]*?)<\/script>/)[1];

const labels = ['Socios y cuotas', 'Eventos y ventas', 'Configuración'];
const sub = 'sub_navigation_Plantillas';
const hidden = 'Administración del sistema';
const selector = '.fi-sidebar-nav .fi-sidebar-group.fi-collapsible[data-group-label]';

function fixture({ active = null, collapsed = [], alpine = true } = {}) {
    const groups = [...labels, sub, ''].map((label) => ({
        dataset: { groupLabel: label },
        classList: { contains: (name) => name === 'fi-active' && groupActive === label },
    }));
    let groupActive = active;
    const callbacks = new Map();
    const frames = [];
    const sidebar = {
        collapsedGroups: collapsed,
        groupIsCollapsed(label) {
            return (this.collapsedGroups ?? []).includes(label);
        },
        toggleCollapsedGroup(label) {
            const current = this.collapsedGroups ?? [];
            this.collapsedGroups = this.groupIsCollapsed(label)
                ? current.filter((value) => value !== label)
                : [...current, label];
        },
    };

    const addListener = (name, callback) => {
        callbacks.set(name, [...(callbacks.get(name) ?? []), callback]);
    };
    const window = {
        Alpine: alpine ? { store: (name) => name === 'sidebar' ? sidebar : undefined } : undefined,
        requestAnimationFrame: (callback) => frames.push(callback),
        addEventListener: addListener,
    };
    const document = {
        addEventListener: (name, callback, capture) => {
            if (name === 'click') {
                assert.equal(capture, true);
            }
            addListener(name, callback);
        },
        querySelectorAll: (value) => {
            assert.equal(value, selector);
            return groups;
        },
    };
    const context = vm.createContext({ window, document });
    const mount = () => vm.runInContext(source, context);
    const fire = (name, event = {}) => {
        for (const callback of callbacks.get(name) ?? []) {
            callback(event);
        }
    };
    const flush = () => {
        while (frames.length) {
            frames.shift()();
        }
    };
    const clickGroup = (label) => {
        const group = groups.find((value) => value.dataset.groupLabel === label);
        const header = { closest: (value) => value === selector ? group : null };
        const target = { closest: (value) => value === '.fi-sidebar-group-btn' ? header : null };

        fire('click', { target });
        // The native Alpine handler runs after the document capture listener.
        sidebar.toggleCollapsedGroup(label);
    };
    const open = () => labels.filter((label) => !sidebar.groupIsCollapsed(label));

    mount();
    flush();

    return {
        callbacks, fire, flush, mount, open, clickGroup, sidebar, window,
        setActive: (label) => { groupActive = label; },
        enableAlpine: () => { window.Alpine = { store: () => sidebar }; },
    };
}

test('al cargar se abre únicamente el grupo activo y se respeta el estado ajeno', () => {
    const f = fixture({ active: labels[1], collapsed: [labels[1], sub, hidden] });

    assert.deepEqual(f.open(), [labels[1]]);
    assert.equal(f.sidebar.groupIsCollapsed(sub), true);
    assert.equal(f.sidebar.groupIsCollapsed(hidden), true);
});

test('en Inicio se cierran los grupos sin ocultar el acceso no agrupado', () => {
    const f = fixture({ collapsed: null });

    assert.deepEqual(f.open(), []);
    assert.equal(f.sidebar.groupIsCollapsed(''), false);
});

test('al abrir un grupo se cierran los demás y el control nativo permite cerrar el último', () => {
    const f = fixture({ active: labels[0] });

    f.clickGroup(labels[1]);
    assert.deepEqual(f.open(), [labels[1]]);
    f.clickGroup(labels[1]);
    assert.deepEqual(f.open(), []);
    f.clickGroup(labels[2]);
    assert.deepEqual(f.open(), [labels[2]]);
});

test('los controles de subnavegación conservan su propio comportamiento', () => {
    const f = fixture({ active: labels[0], collapsed: [sub] });

    f.clickGroup(sub);
    assert.deepEqual(f.open(), [labels[0]]);
    assert.equal(f.sidebar.groupIsCollapsed(sub), false);
});

test('los clics fuera de las cabeceras no modifican el acordeón', () => {
    const f = fixture({ active: labels[0] });

    f.fire('click', { target: { closest: () => null } });
    assert.deepEqual(f.open(), [labels[0]]);
});

test('una navegación de Livewire o el historial vuelve a mostrar el grupo activo', () => {
    const f = fixture({ active: labels[0] });

    f.setActive(labels[2]);
    f.fire('livewire:navigated');
    f.flush();
    assert.deepEqual(f.open(), [labels[2]]);
    f.setActive(labels[1]);
    f.fire('pageshow');
    f.flush();
    assert.deepEqual(f.open(), [labels[1]]);
});

test('espera a Alpine y no duplica los escuchadores al evaluar otra vez el script', () => {
    const f = fixture({ active: labels[2], alpine: false });

    f.enableAlpine();
    f.fire('alpine:initialized');
    f.flush();
    assert.deepEqual(f.open(), [labels[2]]);
    f.mount();
    assert.equal(f.callbacks.get('click').length, 1);
    assert.equal(f.callbacks.get('livewire:navigated').length, 1);
});
