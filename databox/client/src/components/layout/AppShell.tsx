'use client';

import {PropsWithChildren} from 'react';
import {useAuth} from '@/lib/auth/AuthProvider';
import {LeftPanel} from './LeftPanel';
import {TopBar} from './TopBar';
import {useLayoutStore} from './layoutStore';
import {cn} from '@alchemy/ui/utils/cn';
import {GlobalToasts} from '@/features/upload/GlobalToasts';
import {ExportWatcher} from '@/features/assets/ExportWatcher';
import {TicketButton} from '@/features/ticketing/TicketButton';
import {AppDndProvider} from '@/features/dnd/AppDndProvider';
import {WorkspaceTermsGate} from '@/features/workspaces/terms/WorkspaceTermsGate';
import {ImpersonationBanner} from '@/features/impersonation/ImpersonationBanner';
import {useResizablePanel} from '@/hooks/useResizablePanel';
import {ResizeHandle} from '@/components/ui/resize-handle';
import {useStoryRenditionRefresh} from '@/features/stories/useStoryRenditionRefresh';
import {RenditionUpdateFeed} from '@/lib/realtime/renditionUpdates';

export function AppShell({children}: PropsWithChildren) {
    const {status} = useAuth();
    const leftPanelOpen = useLayoutStore(s => s.leftPanelOpen);
    const panel = useResizablePanel('left-panel');
    useStoryRenditionRefresh();

    return (
        <AppDndProvider>
            <div className="flex h-[100dvh] w-full flex-col overflow-hidden">
                <TopBar />
                <ImpersonationBanner />
                <div className="relative flex min-h-0 flex-1">
                    <aside
                        data-testid="left-panel-aside"
                        style={leftPanelOpen ? {width: panel.width} : undefined}
                        className={cn(
                            'flex shrink-0 flex-col border-r bg-sidebar text-sidebar-foreground',
                            // No room next to it: over the results
                            'max-sm:absolute max-sm:inset-y-0 max-sm:left-0 max-sm:z-40 max-sm:max-w-full max-sm:shadow-lg',
                            // Follows the pointer as it is resized, and
                            // takes the remembered width without animating
                            panel.loaded &&
                                !panel.resizing &&
                                'transition-[width] duration-200',
                            !leftPanelOpen && 'w-0 overflow-hidden border-r-0'
                        )}
                    >
                        {leftPanelOpen ? <LeftPanel /> : null}
                    </aside>
                    {leftPanelOpen ? (
                        <ResizeHandle
                            panel={panel}
                            className="max-sm:hidden"
                            data-testid="left-panel-resize"
                        />
                    ) : null}
                    <main className="relative flex min-w-0 flex-1 flex-col overflow-hidden">
                        {children}
                    </main>
                </div>
                <RenditionUpdateFeed />
                {status === 'authenticated' ? (
                    <>
                        <GlobalToasts />
                        <ExportWatcher />
                        <TicketButton />
                        <WorkspaceTermsGate />
                    </>
                ) : null}
            </div>
        </AppDndProvider>
    );
}
