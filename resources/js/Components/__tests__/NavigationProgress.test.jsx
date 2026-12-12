// @vitest-environment jsdom
import React from 'react';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import NavigationProgress from '../NavigationProgress.jsx';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;

const listeners = new Map();

vi.mock('@inertiajs/react', () => ({
    router: {
        on: vi.fn((event, callback) => {
            listeners.set(event, callback);
            return () => listeners.delete(event);
        }),
    },
}));

let host;
let root;

function mount() {
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
    act(() => root.render(<NavigationProgress />));
}

function emit(event, detail = {}) {
    act(() => listeners.get(event)?.({ detail }));
}

describe('NavigationProgress', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        listeners.clear();
    });

    afterEach(() => {
        act(() => root?.unmount());
        host?.remove();
        root = null;
        host = null;
        vi.useRealTimers();
    });

    it('shows accessible, theme-driven progress feedback for slow page visits', () => {
        mount();
        expect(host.querySelector('.navigation-progress')).toBeNull();

        emit('start');
        act(() => vi.advanceTimersByTime(120));

        expect(host.querySelector('[role="status"]').textContent).toBe('Loading page');
        expect(host.querySelector('[role="progressbar"]').getAttribute('aria-valuetext')).toBe('Loading page');
        expect(host.querySelector('.navigation-progress__spinner')).not.toBeNull();
    });

    it('uses reported progress and remains visible briefly after navigation finishes', () => {
        mount();
        emit('start');
        emit('progress', { progress: { percentage: 46 } });

        const progressbar = host.querySelector('[role="progressbar"]');
        expect(progressbar.getAttribute('aria-valuenow')).toBe('46');
        expect(host.querySelector('.navigation-progress__bar').style.width).toBe('46%');

        emit('finish');
        expect(host.querySelector('[role="progressbar"]').getAttribute('aria-valuenow')).toBe('100');

        act(() => vi.advanceTimersByTime(319));
        expect(host.querySelector('.navigation-progress')).not.toBeNull();
        act(() => vi.advanceTimersByTime(1));
        expect(host.querySelector('.navigation-progress')).toBeNull();
    });

    it('does not flash for a visit completed before the visibility delay', () => {
        mount();
        emit('start');
        act(() => vi.advanceTimersByTime(60));
        emit('finish');
        act(() => vi.advanceTimersByTime(500));

        expect(host.querySelector('.navigation-progress')).toBeNull();
    });

    it('ignores a stale finish event when a newer page visit is active', () => {
        mount();
        const firstVisit = {};
        const nextVisit = {};
        emit('start', { visit: firstVisit });
        emit('progress', { visit: firstVisit, progress: { percentage: 30 } });
        emit('start', { visit: nextVisit });
        emit('finish', { visit: firstVisit });

        expect(host.querySelector('[role="progressbar"]')).not.toBeNull();
        expect(host.querySelector('[role="progressbar"]').getAttribute('aria-valuenow')).toBe('30');

        emit('progress', { visit: nextVisit, progress: { percentage: 60 } });
        expect(host.querySelector('[role="progressbar"]').getAttribute('aria-valuenow')).toBe('60');
    });

    it('unsubscribes from Inertia events when unmounted', () => {
        mount();
        act(() => root.unmount());
        root = null;

        expect(listeners.size).toBe(0);
    });
});
