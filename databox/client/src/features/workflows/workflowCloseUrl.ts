import {pathOf} from '@/components/modals/routeOrigins';
import {splitRoutePath} from '@/lib/navigation/routePath';
import {routes, UNKNOWN_RENDITION} from '@/lib/routes';

const workflowPanelHash = '#panel=workflow';

/**
 * The asset of the run, on the workflow tab of its panel: the viewer the run
 * was opened from, when it was, so that it closes to where it was opened from.
 */
export function assetViewUrl(origin: string, assetId: string): string {
    const viewer = routes.assetView(assetId, '');

    return pathOf(origin).startsWith(viewer)
        ? `${origin.split('#')[0]}${workflowPanelHash}`
        : routes.assetView(assetId, UNKNOWN_RENDITION, workflowPanelHash);
}

/**
 * Where closing a run leads from `origin`: back to the list of all the runs
 * when opened from it, else to the workflow tab of its asset. Until the run is
 * loaded, its asset is the one of the viewer it was opened from, if any.
 */
export function workflowCloseUrl(
    origin: string,
    assetId: string | undefined
): string {
    const path = pathOf(origin);
    if (path === routes.workflows()) {
        return origin;
    }

    const id = assetId ?? splitRoutePath(path, routes.assets())?.[0];

    return id ? assetViewUrl(origin, id) : origin;
}
