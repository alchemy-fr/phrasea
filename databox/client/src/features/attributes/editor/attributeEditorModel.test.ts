import {describe, expect, it} from 'vitest';
import type {
    AssetAnnotation,
    Attribute,
    AttributeDefinition,
} from '@/types/api';
import {
    AssetTypeFilter,
    AttributeBatchActionEnum,
    AttributeType,
} from '@/types/api';
import {createI18n} from '@/i18n';
import {
    type AttributeIndex,
    buildAttributeIndex,
    computeBatchActions,
    type DefinitionIndex,
    getAttributeErrors,
} from './attributeEditorModel';

function definition(
    id: string,
    props: Partial<AttributeDefinition> = {}
): AttributeDefinition {
    return {
        id,
        name: id,
        displayName: id,
        type: AttributeType.Text,
        multiple: false,
        canEdit: true,
        ...props,
    } as AttributeDefinition;
}

function attribute(
    id: string,
    def: AttributeDefinition,
    value: unknown,
    assetAnnotations?: AssetAnnotation[]
): Attribute {
    return {
        id,
        definition: def,
        value,
        multiple: def.multiple,
        origin: 'human',
        ...(assetAnnotations ? {assetAnnotations} : {}),
    } as unknown as Attribute;
}

const rect: AssetAnnotation = {
    id: 'a1',
    type: 'rect',
    x: 0.1,
    y: 0.1,
    w: 0.2,
    h: 0.2,
};

describe('annotations in the attribute editor model', () => {
    const single = definition('d1');
    const multi = definition('d2', {multiple: true});
    const definitions: DefinitionIndex = {d1: single, d2: multi};

    it('keeps the annotations of the stored values', () => {
        const index = buildAttributeIndex(definitions, [
            attribute('x1', single, 'hello', [rect]),
            attribute('x2', multi, 'a'),
        ]);
        expect(index.d1['_']).toMatchObject({
            value: 'hello',
            annotations: [rect],
        });
        expect(index.d2['_']).toEqual([{id: 'x2', value: 'a', invalid: false}]);
    });

    it('sends the annotations of a new or changed value', () => {
        const remote = buildAttributeIndex(definitions, [
            attribute('x1', single, 'hello'),
        ]);
        const current = {
            d1: {_: {...remote.d1['_']!, annotations: [rect]}},
            d2: {_: [{id: 'new-1', value: 'b', annotations: [rect]}]},
        };
        expect(computeBatchActions(current, definitions, remote)).toEqual([
            {
                action: AttributeBatchActionEnum.Set,
                definitionId: 'd1',
                value: 'hello',
                locale: undefined,
                annotations: [rect],
            },
            {
                action: AttributeBatchActionEnum.Add,
                definitionId: 'd2',
                value: 'b',
                locale: undefined,
                annotations: [rect],
            },
        ]);
    });

    it('removes the annotations with an empty list, and nothing else when untouched', () => {
        const remote = buildAttributeIndex(definitions, [
            attribute('x1', single, 'hello', [rect]),
            attribute('x2', multi, 'a', [rect]),
        ]);
        expect(computeBatchActions(remote, definitions, remote)).toEqual([]);

        const current = {
            d1: {_: {...remote.d1['_']!, annotations: []}},
            d2: {
                _: [{...(remote.d2['_'] as any)[0], value: 'a2'}],
            },
        };
        expect(computeBatchActions(current, definitions, remote)).toEqual([
            {
                action: AttributeBatchActionEnum.Set,
                definitionId: 'd1',
                value: 'hello',
                locale: undefined,
                annotations: [],
            },
            {
                action: AttributeBatchActionEnum.Set,
                id: 'x2',
                definitionId: 'd2',
                value: 'a2',
                locale: undefined,
                annotations: [rect],
            },
        ]);
    });
});

describe('limits in the attribute editor model', () => {
    const {t} = createI18n('en');
    const editable = {editable: true, editableInGui: true, enabled: true};
    const title = definition('title', {...editable, maxLength: 5});
    const keywords = definition('keywords', {
        ...editable,
        type: AttributeType.Keyword,
        multiple: true,
        minEntries: 2,
        maxEntries: 3,
    });
    const definitions: DefinitionIndex = {title, keywords};
    const target = AssetTypeFilter.Asset;

    describe('creating an asset', () => {
        const errorsOf = (
            current: AttributeIndex,
            defs: DefinitionIndex = definitions
        ) => getAttributeErrors(current, defs, t, {target});

        it('asks for the attributes with a minimum number of values', () => {
            expect(errorsOf({title: {}, keywords: {}})).toEqual({
                keywords: {
                    entries: 'This attribute is mandatory: 2 values at least',
                    localeEntries: {},
                    values: {},
                },
            });
        });

        it('does not count the empty values', () => {
            expect(
                errorsOf({
                    keywords: {
                        _: [
                            {id: 'new-1', value: 'one'},
                            {id: 'new-2', value: '  '},
                            {id: 'new-3', value: ''},
                        ],
                    },
                })
            ).toEqual({
                keywords: {
                    entries: undefined,
                    localeEntries: {_: 'Not enough values: 1, 2 at least'},
                    values: {},
                },
            });
        });

        it('accepts the attributes within their limits', () => {
            expect(
                errorsOf({
                    title: {_: {id: 'new-1', value: 'Hello'}},
                    keywords: {
                        _: [
                            {id: 'new-2', value: 'one'},
                            {id: 'new-3', value: 'two'},
                        ],
                    },
                })
            ).toEqual({});
        });

        it('checks every value', () => {
            expect(
                errorsOf({
                    title: {_: {id: 'new-1', value: 'Hello!'}},
                    keywords: {
                        _: [
                            {id: 'new-2', value: 'one'},
                            {id: 'new-3', value: 'two'},
                        ],
                    },
                })
            ).toEqual({
                title: {
                    entries: undefined,
                    localeEntries: {},
                    values: {
                        'new-1':
                            'This value is too long: 6 characters, 5 at most',
                    },
                },
            });
        });

        it.each<[string, Partial<AttributeDefinition>]>([
            ['filled on its own', {initialValues: {_: '{{ file.name }}'}}],
            ['the user cannot edit', {canEdit: false}],
            ['allowing invalid values', {allowInvalid: true}],
            ['of stories', {target: 2}],
        ])('does not ask for an attribute %s', (_name, props) => {
            expect(
                errorsOf(
                    {keywords: {}},
                    {keywords: {...keywords, ...props} as AttributeDefinition}
                )
            ).toEqual({});
        });
    });

    describe('editing an asset', () => {
        const remote: AttributeIndex = {
            title: {_: {id: 'x1', value: 'Far too long', invalid: false}},
            keywords: {_: [{id: 'x2', value: 'one', invalid: false}]},
        };
        const errorsOf = (current: AttributeIndex) =>
            getAttributeErrors(current, definitions, t, {remote, target});

        it('leaves alone what the asset already holds', () => {
            expect(errorsOf(structuredClone(remote))).toEqual({});
        });

        it('ignores a value added and left empty', () => {
            expect(
                errorsOf({
                    ...remote,
                    keywords: {
                        _: [
                            {id: 'x2', value: 'one', invalid: false},
                            {id: 'new-1', value: ''},
                        ],
                    },
                })
            ).toEqual({});
        });

        it('checks the changed values', () => {
            expect(
                errorsOf({
                    ...remote,
                    title: {
                        _: {id: 'x1', value: 'Still too long', invalid: false},
                    },
                })
            ).toEqual({
                title: {
                    localeEntries: {},
                    values: {
                        x1: 'This value is too long: 14 characters, 5 at most',
                    },
                },
            });
        });

        it('judges the number of values of a touched attribute', () => {
            expect(
                errorsOf({
                    ...remote,
                    keywords: {
                        _: [{id: 'x2', value: 'un', invalid: false}],
                    },
                })
            ).toEqual({
                keywords: {
                    entries: undefined,
                    localeEntries: {_: 'Not enough values: 1, 2 at least'},
                    values: {},
                },
            });
            expect(errorsOf({...remote, keywords: {_: []}})).toEqual({
                keywords: {
                    entries: 'This attribute is mandatory: 2 values at least',
                    localeEntries: {},
                    values: {},
                },
            });
        });

        it('counts each language on its own', () => {
            const two = [
                {id: 'new-1', value: 'un'},
                {id: 'new-2', value: 'deux'},
            ];
            expect(
                errorsOf({
                    ...remote,
                    keywords: {
                        _: [
                            {id: 'x2', value: 'one', invalid: false},
                            {id: 'new-0', value: 'two'},
                        ],
                        fr: two,
                        de: [{id: 'new-3', value: 'eins'}],
                        es: [],
                    },
                })
            ).toEqual({
                keywords: {
                    entries: undefined,
                    localeEntries: {de: 'Not enough values: 1, 2 at least'},
                    values: {},
                },
            });
        });
    });
});
