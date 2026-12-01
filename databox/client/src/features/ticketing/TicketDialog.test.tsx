import {beforeEach, describe, expect, it, vi} from 'vitest';
import {fireEvent, render, screen, waitFor} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {Tooltip as TooltipPrimitive} from 'radix-ui';
import {createI18n} from '@/i18n';
import {TicketDialog} from './TicketDialog';
import type {
    CreateTicketPayload,
    CreateTicketResult,
    TicketAssigneeSearchResult,
} from './types';

const screenshot = vi.hoisted(() => ({
    isScreenCaptureSupported: () => true,
    captureScreenshot: vi.fn<() => Promise<string>>(),
    imageFileToDataUrl: vi.fn(),
}));
vi.mock('./screenshot', () => screenshot);

const api = vi.hoisted(() => ({
    createTicket:
        vi.fn<(payload: CreateTicketPayload) => Promise<CreateTicketResult>>(),
    searchAssignees: vi.fn<() => Promise<TicketAssigneeSearchResult>>(),
}));
vi.mock('./api', () => api);

const toast = vi.hoisted(() => ({
    success: vi.fn(),
    warning: vi.fn(),
    error: vi.fn(),
}));
vi.mock('sonner', () => ({toast}));

vi.mock('@/lib/auth/AuthProvider', () => ({
    useAuth: () => ({user: {id: 'u1', username: 'jdoe'}}),
}));

function isHidden(slot: string): boolean {
    return document
        .querySelector(`[data-slot="${slot}"]`)!
        .classList.contains('invisible');
}

function renderDialog() {
    render(
        <QueryClientProvider
            client={
                new QueryClient({defaultOptions: {queries: {retry: false}}})
            }
        >
            <I18nextProvider i18n={createI18n('en')}>
                <TooltipPrimitive.Provider>
                    <TicketDialog
                        open
                        onOpenChange={() => {}}
                        page={{
                            url: 'https://databox/assets',
                            path: '/assets',
                            capturedAt: '2026-10-15T00:00:00Z',
                        }}
                    />
                </TooltipPrimitive.Provider>
            </I18nextProvider>
        </QueryClientProvider>
    );
}

function assigneeField(): string {
    return document.getElementById('ticket-assignee')!.textContent ?? '';
}

async function submit(): Promise<CreateTicketPayload> {
    fireEvent.change(screen.getByLabelText('Summary'), {
        target: {value: 'Broken search'},
    });
    fireEvent.change(screen.getByLabelText('Details'), {
        target: {value: 'Nothing comes back'},
    });
    fireEvent.click(screen.getByRole('button', {name: 'Create ticket'}));
    await waitFor(() => expect(api.createTicket).toHaveBeenCalled());

    return api.createTicket.mock.calls[0][0];
}

const lead = {id: 'acc-lead', displayName: 'Jane Lead'};

describe('TicketDialog', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        api.searchAssignees.mockResolvedValue({items: [], default: lead});
        api.createTicket.mockResolvedValue({
            key: 'DAM-1',
            url: 'https://jira/browse/DAM-1',
            screenshotAttached: false,
            reporterSet: true,
            assigned: true,
        });
    });

    it('hides itself while the page is captured', async () => {
        let hiddenOnCapture: boolean[] = [];
        screenshot.captureScreenshot.mockImplementation(async () => {
            hiddenOnCapture = [
                isHidden('dialog-content'),
                isHidden('dialog-overlay'),
            ];

            return 'data:image/png;base64,AAAA';
        });

        renderDialog();
        fireEvent.click(
            screen.getByRole('button', {name: 'Capture this page'})
        );

        await waitFor(() => screen.getByRole('img', {name: 'Screenshot'}));
        expect(hiddenOnCapture).toEqual([true, true]);
        expect(isHidden('dialog-content')).toBe(false);
        expect(isHidden('dialog-overlay')).toBe(false);
    });

    it('pre-fills the default assignee and sends it', async () => {
        renderDialog();

        await waitFor(() => expect(assigneeField()).toContain('Jane Lead'));
        expect(api.searchAssignees).toHaveBeenCalledWith(
            '',
            expect.any(AbortSignal)
        );
        expect((await submit()).assignee).toBe('acc-lead');
        expect(toast.warning).not.toHaveBeenCalled();
    });

    it('sends no assignee once cleared', async () => {
        renderDialog();

        await waitFor(() => expect(assigneeField()).toContain('Jane Lead'));
        fireEvent.click(
            screen.getByRole('button', {name: 'Clear the assignee'})
        );
        expect(assigneeField()).toContain('Default assignment');
        expect((await submit()).assignee).toBeNull();
    });

    it('leaves the default to the server when it could not be loaded', async () => {
        api.searchAssignees.mockRejectedValue(new Error('down'));
        renderDialog();

        await waitFor(() => expect(api.searchAssignees).toHaveBeenCalled());
        expect(assigneeField()).toContain('Default assignment');
        const payload = await submit();
        expect(payload).toHaveProperty('assignee', undefined);
        expect(toast.error).not.toHaveBeenCalled();
    });

    it('warns when the ticket could not be assigned', async () => {
        api.createTicket.mockResolvedValue({
            key: 'DAM-1',
            url: 'https://jira/browse/DAM-1',
            screenshotAttached: false,
            reporterSet: true,
            assigned: false,
        });
        renderDialog();

        await waitFor(() => expect(assigneeField()).toContain('Jane Lead'));
        await submit();
        await waitFor(() =>
            expect(toast.warning).toHaveBeenCalledWith(
                'The ticket was created but could not be assigned'
            )
        );
    });
});
