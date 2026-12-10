// @vitest-environment jsdom
import React from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const state = vi.hoisted(() => ({ check: null, requestBody: null }));

vi.mock('@/api/client', () => ({
    requestJson: vi.fn((method, _url, options = {}) => {
        if (method === 'get') return Promise.resolve(state.check);
        state.requestBody = options.data;
        return Promise.resolve({ success: true });
    }),
}));
vi.mock('@/utils/toastUtils', () => ({ showToast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('@/Components/Cyber/Map/Dialog.jsx', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('@/Components/Cyber', () => ({
    Alert: ({ children }) => <div>{children}</div>,
    Badge: ({ children }) => <span>{children}</span>,
    Button: ({ children, loading: _loading, ...props }) => <button {...props}>{children}</button>,
    DateInput: ({ id, value, onChange, ...props }) => <input id={id} type="date" value={value} onChange={(event) => onChange(event.target.value)} {...props} />,
    FormField: ({ label, htmlFor, children, error }) => <label htmlFor={htmlFor}>{label}{children}{error}</label>,
    Input: (props) => <input {...props} />,
    Segmented: () => null,
    Textarea: (props) => <textarea {...props} />,
}));
vi.mock('@/Components/Attachments/AttachmentField', () => ({
    default: ({ onChange, required }) => (
        <button type="button" aria-label={required ? 'Attach required document' : 'Attach optional document'} onClick={() => onChange([{ token: 'staged-document' }])}>
            Attach document
        </button>
    ),
}));

const { default: OvertimeRequestForm } = await import('../OvertimeRequestForm.jsx');
const { default: OvertimeDecisionDialog } = await import('@/Pages/Attendance/Components/OvertimeDecisionDialog.jsx');
let root;
let host;

beforeEach(() => {
    state.check = {
        date: '2026-11-29',
        day_type: 'working_day',
        claim_kind: 'hourly',
        eligible: true,
        eligible_minutes: 90,
        punch_out_missing: false,
        rules: { min_block_minutes: 30, rounding_minutes: 15, document_required: true },
    };
    state.requestBody = null;
    globalThis.IS_REACT_ACT_ENVIRONMENT = true;
});

afterEach(() => {
    act(() => root?.unmount());
    host?.remove();
    root = null;
    host = null;
});

async function mount() {
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    await act(async () => {
        root.render(
            <QueryClientProvider client={client}>
                <OvertimeRequestForm open onOpenChange={vi.fn()} />
            </QueryClientProvider>
        );
    });
}

async function changeInput(input, value) {
    await act(async () => {
        const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set;
        setter.call(input, value);
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
        await new Promise((resolve) => setTimeout(resolve, 0));
    });
}

describe('OvertimeRequestForm hourly claims', () => {
    it('blocks submission and explains that a final punch-out must be corrected first', async () => {
        state.check = {
            date: '2026-11-29',
            day_type: 'working_day',
            claim_kind: 'hourly',
            eligible: false,
            eligible_minutes: 0,
            punch_out_missing: true,
            code: 'punch_out_missing',
            message: 'A final punch-out is missing. Correct your attendance before claiming overtime.',
            rules: { min_block_minutes: 30, rounding_minutes: 15, document_required: true },
        };
        await mount();
        await changeInput(host.querySelector('#ot-date'), '2026-11-29');
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)); });

        expect(host.textContent).toContain('Correct your attendance before claiming overtime.');
        expect(host.querySelector('#ot-end')).toBeNull();
        expect(host.querySelector('button[type="submit"]').disabled).toBe(true);
        expect(state.requestBody).toBeNull();
    });

    it('submits the server-eligible minutes, payment and attachment token', async () => {
        await mount();
        await changeInput(host.querySelector('#ot-date'), '2026-11-29');
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)); });

        expect(host.textContent).toContain('Up to 1h 30m of hourly overtime can be claimed.');
        expect(host.querySelector('#ot-minutes')?.value).toBe('90');
        await act(async () => { host.querySelector('[aria-label="Attach required document"]').click(); });
        await act(async () => {
            host.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        expect(state.requestBody).toMatchObject({
            date: '2026-11-29',
            compensation: 'payment',
            minutes: 90,
            attachment_tokens: ['staged-document'],
        });
    });

    describe('OvertimeDecisionDialog hourly approvals', () => {
        it('sends an adjusted minute total and requires an adjustment reason', async () => {
            const onConfirm = vi.fn();
            host = document.createElement('div');
            document.body.appendChild(host);
            root = createRoot(host);
            await act(async () => {
                root.render(
                    <OvertimeDecisionDialog
                        claim={{ claim_type: 'working_day', claim_kind: 'hourly', compensation: 'payment', requested_minutes: 90 }}
                        busy={false}
                        onConfirm={onConfirm}
                        onClose={vi.fn()}
                    />
                );
            });

            await changeInput(host.querySelector('#ot-minutes'), '60');
            expect(host.textContent).toContain('Why are the minutes changed?');
            await act(async () => {
                const reason = host.querySelector('#ot-adjust');
                const setter = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value').set;
                setter.call(reason, 'Attendance review confirmed the shorter time.');
                reason.dispatchEvent(new Event('input', { bubbles: true }));
                reason.dispatchEvent(new Event('change', { bubbles: true }));
            });
            await act(async () => {
                host.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            });

            expect(onConfirm).toHaveBeenCalledWith({
                adjusted_minutes: 60,
                adjust_reason: 'Attendance review confirmed the shorter time.',
            });
        });
    });
});
