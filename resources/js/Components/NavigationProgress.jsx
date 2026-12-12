import React, { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';

const SHOW_DELAY_MS = 120;
const FINISH_DELAY_MS = 320;

export default function NavigationProgress() {
    const [state, setState] = useState({ visible: false, progress: null });
    const visibleRef = useRef(false);
    const activeVisitRef = useRef(null);
    const startTimer = useRef(null);
    const finishTimer = useRef(null);

    useEffect(() => {
        const onStart = router.on('start', (event) => {
            clearTimeout(startTimer.current);
            clearTimeout(finishTimer.current);
            activeVisitRef.current = event.detail?.visit ?? null;
            startTimer.current = setTimeout(() => {
                visibleRef.current = true;
                setState({ visible: true, progress: null });
            }, SHOW_DELAY_MS);
        });

        const onProgress = router.on('progress', (e) => {
            if (activeVisitRef.current && e.detail?.visit && e.detail.visit !== activeVisitRef.current) {
                return;
            }

            const pct = e.detail?.progress?.percentage;
            if (pct != null) {
                clearTimeout(startTimer.current);
                visibleRef.current = true;
                setState({ visible: true, progress: Math.min(Math.round(pct), 90) });
            }
        });

        const onFinish = router.on('finish', (event) => {
            if (activeVisitRef.current && event.detail?.visit && event.detail.visit !== activeVisitRef.current) {
                return;
            }

            clearTimeout(startTimer.current);
            activeVisitRef.current = null;
            if (!visibleRef.current) {
                return;
            }

            setState({ visible: true, progress: 100 });
            finishTimer.current = setTimeout(() => {
                visibleRef.current = false;
                setState({ visible: false, progress: null });
            }, FINISH_DELAY_MS);
        });

        return () => {
            clearTimeout(startTimer.current);
            clearTimeout(finishTimer.current);
            activeVisitRef.current = null;
            visibleRef.current = false;
            onStart();
            onProgress();
            onFinish();
        };
    }, []);

    if (!state.visible) {
        return null;
    }

    const isIndeterminate = state.progress === null;
    const progressValue = state.progress;

    return (
        <div className="navigation-progress" data-indeterminate={isIndeterminate ? '' : undefined}>
            <div
                className="navigation-progress__track"
                role="progressbar"
                aria-label="Page loading"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={progressValue ?? undefined}
                aria-valuetext={isIndeterminate ? 'Loading page' : undefined}
            >
                <div
                    className="navigation-progress__bar"
                    style={isIndeterminate ? undefined : { width: `${progressValue}%` }}
                />
            </div>
            <div className="navigation-progress__status" role="status" aria-live="polite">
                <span className="navigation-progress__spinner" aria-hidden="true" />
                <span>Loading page</span>
            </div>
        </div>
    );
}
