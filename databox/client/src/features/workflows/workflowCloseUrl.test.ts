import {describe, expect, it} from 'vitest';
import {workflowCloseUrl} from './workflowCloseUrl';

describe('workflowCloseUrl', () => {
    it('goes back to the viewer it was opened from, on the workflow tab', () => {
        expect(workflowCloseUrl('/assets/a/r?story=s#panel=info', 'a')).toBe(
            '/assets/a/r?story=s#panel=workflow'
        );
    });

    it('opens the viewer of its asset when opened from elsewhere', () => {
        expect(workflowCloseUrl('/assets', 'a')).toBe(
            '/assets/a/_#panel=workflow'
        );
        expect(workflowCloseUrl('/assets/b/r', 'a')).toBe(
            '/assets/a/_#panel=workflow'
        );
    });

    it('goes back to the viewer it was opened from before the run is loaded', () => {
        expect(workflowCloseUrl('/assets/a/_', undefined)).toBe(
            '/assets/a/_#panel=workflow'
        );
    });

    it('goes back to where it was opened from while its asset is unknown', () => {
        expect(workflowCloseUrl('/assets', undefined)).toBe('/assets');
        expect(workflowCloseUrl('/baskets/b/view', undefined)).toBe(
            '/baskets/b/view'
        );
    });

    it('goes back to the list of all the runs', () => {
        expect(workflowCloseUrl('/admin/workflows', 'a')).toBe(
            '/admin/workflows'
        );
    });

    it('keeps the filters of the list of all the runs', () => {
        expect(
            workflowCloseUrl('/admin/workflows?task=t&sort=started_asc', 'a')
        ).toBe('/admin/workflows?task=t&sort=started_asc');
    });
});
