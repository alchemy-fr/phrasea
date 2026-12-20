import type {useTranslation} from 'react-i18next';
import {AttributeType} from '@/types/api';

type TFunction = ReturnType<typeof useTranslation>['t'];

/**
 * Name of an attribute type. `/field-types` gives the same names, but only for
 * the types an attribute can be created with.
 */
export function getAttributeTypeLabel(
    t: TFunction,
    type: AttributeType
): string {
    switch (type) {
        case AttributeType.Boolean:
            return t('attribute.type.boolean', 'Boolean');
        case AttributeType.Code:
            return t('attribute.type.code', 'Code');
        case AttributeType.CollectionPath:
            return t('attribute.type.collection_path', 'Collection');
        case AttributeType.Color:
            return t('attribute.type.color', 'Color');
        case AttributeType.Date:
            return t('attribute.type.date', 'Date');
        case AttributeType.DateTime:
            return t('attribute.type.date_time', 'Date & Time');
        case AttributeType.Duration:
            return t('attribute.type.duration', 'Duration');
        case AttributeType.Entity:
            return t('attribute.type.entity', 'Entity');
        case AttributeType.FileFamily:
            return t('attribute.type.file_family', 'File family');
        case AttributeType.FileType:
            return t('attribute.type.file_type', 'File type');
        case AttributeType.GeoPoint:
            return t('attribute.type.geo_point', 'Geo point');
        case AttributeType.Html:
            return t('attribute.type.html', 'HTML');
        case AttributeType.Id:
            return t('attribute.type.id', 'ID');
        case AttributeType.Ip:
            return t('attribute.type.ip', 'IP');
        case AttributeType.Json:
            return t('attribute.type.json', 'JSON');
        case AttributeType.Keyword:
            return t('attribute.type.keyword', 'Keyword');
        case AttributeType.Number:
            return t('attribute.type.number', 'Number');
        case AttributeType.Privacy:
            return t('attribute.type.privacy', 'Privacy');
        case AttributeType.AssetStatus:
            return t('attribute.type.asset_status', 'Asset status');
        case AttributeType.Rendition:
            return t('attribute.type.rendition', 'Rendition');
        case AttributeType.FileSize:
            return t('attribute.type.filesize', 'File size');
        case AttributeType.Story:
            return t('attribute.type.story', 'Story');
        case AttributeType.Asset:
            return t('attribute.type.asset', 'Asset');
        case AttributeType.Text:
            return t('attribute.type.text', 'Text');
        case AttributeType.Textarea:
            return t('attribute.type.textarea', 'Textarea');
        case AttributeType.User:
            return t('attribute.type.user', 'User');
        case AttributeType.WebVtt:
            return t('attribute.type.web_vtt', 'WebVTT subtitles');
        case AttributeType.Workspace:
            return t('attribute.type.workspace', 'Workspace');
        default:
            // A type of the API this client does not know yet
            return type satisfies never;
    }
}
