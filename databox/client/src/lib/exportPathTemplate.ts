/**
 * The variables of the export path templates (ExportPathTemplate on the API),
 * used by the Remote export automations and the export archives.
 */
export const exportPathVariables = [
    'assetId',
    'title',
    'rendition',
    'ext',
    'originalName',
    'workspace',
    'collection',
    'date',
];

/** The path of the files in an export archive when none is set */
export const defaultArchiveFileNameTemplate = '{title}-{rendition}.{ext}';

export function formatExportPathVariables(): string {
    return exportPathVariables.map(v => `{${v}}`).join(', ');
}
