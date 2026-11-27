import {describe, expect, it} from 'vitest';
import {getMIMETypeFromExtension, getMIMETypeFromFile} from './mimeTypes';

describe('getMIMETypeFromExtension', () => {
    it.each([
        ['jpg', 'image/jpeg'],
        ['wmv', 'video/x-ms-wmv'],
        ['mp4', 'video/mp4'],
        ['psb', 'image/vnd.adobe.photoshop'],
        ['indd', 'application/x-indesign'],
        ['INDT', 'application/x-indesign'],
        ['idml', 'application/vnd.adobe.indesign-idml-package'],
        ['prproj', 'application/vnd.adobe.premiere-project'],
        ['aep', 'application/vnd.adobe.aftereffects.project'],
        ['ait', 'application/illustrator'],
        ['pps', 'application/vnd.ms-powerpoint'],
        ['xlt', 'application/vnd.ms-excel'],
        ['unknownext', undefined],
        [undefined, undefined],
    ])('%s → %s', (extension, expected) => {
        expect(getMIMETypeFromExtension(extension)).toBe(expected);
    });
});

describe('getMIMETypeFromFile', () => {
    it('prefers the type given by the browser', () => {
        expect(
            getMIMETypeFromFile(new File([''], 'a.psd', {type: 'image/x'}))
        ).toBe('image/x');
    });

    it('falls back to the extension', () => {
        expect(getMIMETypeFromFile(new File([''], 'a.IDMS'))).toBe(
            'application/vnd.adobe.indesign-idms'
        );
    });
});
