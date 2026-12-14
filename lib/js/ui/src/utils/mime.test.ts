import {describe, expect, it} from 'vitest';
import {
    describeAllowedTypes,
    FileFamily,
    FileKind,
    getFileFamily,
    getFileKind,
    getMimeTypeFromFile,
    toDropzoneAccept,
} from './mime';

describe('getFileKind', () => {
    it.each([
        ['image/jpeg', FileKind.Image],
        ['IMAGE/PNG', FileKind.Image],
        ['audio/mpeg', FileKind.Audio],
        ['video/mp4', FileKind.Video],
        ['application/pdf', FileKind.Document],
        ['text/csv; charset=utf-8', FileKind.Document],
        ['font/woff2', FileKind.Unknown],
        ['', FileKind.Unknown],
        [undefined, FileKind.Unknown],
        [null, FileKind.Unknown],
    ])('%s → %s', (mime, expected) => {
        expect(getFileKind(mime)).toBe(expected);
    });
});

describe('getFileFamily', () => {
    it.each([
        ['image/jpeg', FileFamily.Image],
        ['application/x-photoshop', FileFamily.Image],
        ['audio/mpeg', FileFamily.Audio],
        ['video/mp4', FileFamily.Video],
        ['application/mxf', FileFamily.Video],
        ['application/pdf', FileFamily.Document],
        ['text/csv; charset=utf-8', FileFamily.Document],
        ['IMAGE/PNG', FileFamily.Image],
        ['application/x-indesign', FileFamily.Image],
        ['application/vnd.rn-realmedia', FileFamily.Video],
        ['application/x-pdf', FileFamily.Document],
        [
            'application/vnd.oasis.opendocument.presentation',
            FileFamily.Document,
        ],
        ['application/zip', FileFamily.Other],
        ['', FileFamily.Other],
        [undefined, FileFamily.Other],
    ])('%s → %s', (mime, expected) => {
        expect(getFileFamily(mime)).toBe(expected);
    });
});

describe('getMimeTypeFromFile', () => {
    it('prefers the type given by the browser', () => {
        expect(
            getMimeTypeFromFile(new File([''], 'a.psd', {type: 'image/x'}))
        ).toBe('image/x');
    });

    it('falls back to the extension', () => {
        expect(getMimeTypeFromFile(new File([''], 'a.PSD'))).toBe(
            'image/vnd.adobe.photoshop'
        );
        expect(getMimeTypeFromFile(new File([''], 'song.wma'))).toBe(
            'audio/x-ms-wma'
        );
        expect(getMimeTypeFromFile(new File([''], 'clip.WMV'))).toBe(
            'video/x-ms-wmv'
        );
        expect(getMimeTypeFromFile(new File([''], 'a.unknown'))).toBe(
            undefined
        );
    });

    it.each([
        ['a.indt', 'application/x-indesign'],
        ['a.idml', 'application/vnd.adobe.indesign-idml-package'],
        ['a.idms', 'application/vnd.adobe.indesign-idms'],
        ['a.icml', 'application/vnd.adobe.incopy-icml'],
        ['a.ai', 'application/illustrator'],
        ['a.ait', 'application/illustrator'],
        ['a.aep', 'application/vnd.adobe.aftereffects.project'],
        ['a.prproj', 'application/vnd.adobe.premiere-project'],
        ['a.psdt', 'image/vnd.adobe.photoshop'],
        ['a.eps', 'application/postscript'],
        ['a.epsf', 'application/postscript'],
        ['a.epsi', 'application/postscript'],
        ['a.ps', 'application/postscript'],
        ['a.dng', 'image/x-adobe-dng'],
        ['a.emf', 'image/emf'],
        ['a.wmf', 'image/wmf'],
        ['a.svgz', 'image/svg+xml'],
        ['a.mht', 'application/x-mimearchive'],
        ['a.mhtml', 'application/x-mimearchive'],
        ['a.ppa', 'application/vnd.ms-powerpoint'],
    ])('falls back to the type of %s', (name, expected) => {
        expect(getMimeTypeFromFile(new File([''], name))).toBe(expected);
    });
});

describe('toDropzoneAccept', () => {
    it('accepts everything without restriction', () => {
        expect(toDropzoneAccept({})).toBeUndefined();
        expect(toDropzoneAccept({'*/*': []})).toBeUndefined();
    });

    it('keeps the allowed types', () => {
        expect(toDropzoneAccept({'image/*': ['.jpg']})).toEqual({
            'image/*': ['.jpg'],
        });
    });
});

describe('describeAllowedTypes', () => {
    it('lists the extensions, or the MIME type without any', () => {
        expect(
            describeAllowedTypes({
                'image/jpeg': ['.jpg', '.jpeg'],
                'image/pjpeg': ['.jpg'],
                'video/*': [],
            })
        ).toBe('JPG, JPEG, video/*');
    });

    it('describes nothing when every type is allowed', () => {
        expect(describeAllowedTypes({})).toBeUndefined();
        expect(describeAllowedTypes({'*/*': []})).toBeUndefined();
    });
});
