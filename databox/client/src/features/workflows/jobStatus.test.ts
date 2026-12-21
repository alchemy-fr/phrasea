import {describe, expect, it} from 'vitest';
import type {TFunction} from 'i18next';
import {JobStatus} from '@/types/api';
import {canRerunJob, jobStatusKey, jobStatusLabel} from './jobStatus';

const t = ((_key: string, fallback: string) => fallback) as TFunction;

describe('jobStatus', () => {
    it('labels a job waiting for a new attempt', () => {
        expect(jobStatusKey(JobStatus.Retrying)).toBe('retrying');
        expect(jobStatusLabel(JobStatus.Retrying, t)).toBe('Retrying');
    });

    it('labels a job that was not triggered yet', () => {
        expect(jobStatusKey(undefined)).toBe('none');
        expect(jobStatusLabel(undefined, t)).toBe('Not started');
    });

    it('reruns only the jobs that are over', () => {
        const rerunnable = (status?: JobStatus) =>
            canRerunJob({jobId: 'j', name: 'J', status});

        expect(rerunnable(JobStatus.Failure)).toBe(true);
        expect(rerunnable(JobStatus.Success)).toBe(true);
        expect(rerunnable(JobStatus.Retrying)).toBe(false);
        expect(rerunnable(JobStatus.Running)).toBe(false);
        expect(rerunnable(JobStatus.Triggered)).toBe(false);
        expect(rerunnable(undefined)).toBe(false);
    });

    it('does not rerun a job missing from the definition', () => {
        expect(
            canRerunJob({
                jobId: 'j',
                name: 'J',
                status: JobStatus.Failure,
                missing: true,
            })
        ).toBe(false);
    });
});
