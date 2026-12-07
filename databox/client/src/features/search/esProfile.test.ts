import {describe, expect, it} from 'vitest';
import {summarizeProfile} from './esProfile';

const ms = (value: number) => value * 1_000_000;

function shard(factor: number) {
    return {
        id: `[node][asset][${factor}]`,
        searches: [
            {
                rewrite_time: ms(1 * factor),
                query: [
                    {
                        type: 'BooleanQuery',
                        description: '+deleted:F +(name:anne~2)',
                        time_in_nanos: ms(10 * factor),
                        children: [
                            {
                                type: 'TermQuery',
                                description: 'deleted:F',
                                time_in_nanos: ms(2 * factor),
                            },
                        ],
                    },
                ],
            },
        ],
        aggregations: [
            {
                type: 'GlobalOrdinalsStringTermsAggregator',
                description: '@collection',
                time_in_nanos: ms(4 * factor),
                children: [
                    {type: 'Sub', description: 'x', time_in_nanos: ms(1)},
                ],
            },
        ],
        fetch: {
            type: 'fetch',
            description: '',
            time_in_nanos: ms(20 * factor),
            children: [
                {type: 'HighlightPhase', time_in_nanos: ms(18 * factor)},
            ],
        },
    };
}

describe('summarizeProfile', () => {
    it('gives each step on the slowest shard and over every shard', () => {
        const summary = summarizeProfile({shards: [shard(1), shard(3)]});

        expect(summary.shards).toBe(2);
        expect(
            summary.rows.map(({key, group, label, depth, maxMs, totalMs}) => [
                key,
                group,
                label,
                depth,
                maxMs,
                totalMs,
            ])
        ).toEqual([
            [
                'query.0.0',
                'query',
                'BooleanQuery +deleted:F +(name:anne~2)',
                0,
                30,
                40,
            ],
            ['query.0.0.0', 'query', 'TermQuery deleted:F', 1, 6, 8],
            ['rewrite', 'query', 'rewrite', 0, 3, 4],
            [
                'aggregation.0',
                'aggregation',
                'GlobalOrdinalsStringTermsAggregator @collection',
                0,
                12,
                16,
            ],
            ['fetch', 'fetch', 'fetch', 0, 60, 80],
            ['fetch.0', 'fetch', 'HighlightPhase', 1, 54, 72],
        ]);
    });

    it('cuts the long query descriptions', () => {
        const {rows} = summarizeProfile({
            shards: [
                {
                    searches: [
                        {
                            query: [
                                {
                                    type: 'BooleanQuery',
                                    description: 'x'.repeat(500),
                                    time_in_nanos: 1,
                                },
                            ],
                        },
                    ],
                },
            ],
        });

        expect(rows[0].label).toBe(`BooleanQuery ${'x'.repeat(160)}…`);
    });

    it('reads a profile without shards', () => {
        expect(summarizeProfile({})).toEqual({shards: 0, rows: []});
    });
});
