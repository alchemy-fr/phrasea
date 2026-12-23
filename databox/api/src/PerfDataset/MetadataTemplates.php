<?php

declare(strict_types=1);

namespace App\PerfDataset;

/**
 * File metadata as the metadata reader stores them: {"<ExifTool group>": {"<tag>": ["value", …]}}.
 *
 * The JSON is written by hand: every value given here is made of letters, digits, spaces and
 * plain punctuation, so nothing needs escaping, in JSON nor in COPY.
 */
final class MetadataTemplates
{
    private const array SOFTWARE = ['Adobe Photoshop Lightroom Classic 13.2', 'Capture One 23', 'Adobe Photoshop 25.5', 'darktable 4.6', 'DxO PhotoLab 7'];
    private const array LENSES = ['RF85mm F1.2 L USM', 'NIKKOR Z 24-70mm f/2.8 S', 'FE 70-200mm F2.8 GM OSS II', 'XF 35mm F1.4 R', 'Summilux 28 f/1.7 ASPH'];
    private const array GENRES = ['Podcast', 'Interview', 'Ambient', 'Jingle', 'Speech', 'Classical'];

    /**
     * @param array{mime: string, type: string, width: int, height: int, title: string, keywords: list<string>, shot: string, credit: string, city: string, country: string, lat: float, lon: float, make: string, model: string, iso: int, duration: float, caption: string} $facts
     */
    public static function build(int $family, array $facts): string
    {
        $keywords = '"'.implode('","', $facts['keywords']).'"';
        $title = $facts['title'];
        $credit = $facts['credit'];
        $dc = sprintf('"XMP-dc":{"Title":["%s"],"Creator":["%s"],"Subject":[%s],"Rights":["%s all rights reserved"],"Description":["%s"]}', $title, $credit, $keywords, $credit, $facts['caption']);

        return match ($family) {
            Skeleton::FAMILY_IMAGE => sprintf(
                '{"File":{"FileType":["%s"],"MIMEType":["%s"],"ImageWidth":["%d"],"ImageHeight":["%d"],"BitsPerSample":["8"],"ColorComponents":["3"]},'
                .'"IFD0":{"Make":["%s"],"Model":["%s"],"Orientation":["%d"],"XResolution":["300"],"YResolution":["300"],"Software":["%s"],"Artist":["%s"],"Copyright":["%s"]},'
                .'"ExifIFD":{"ExposureTime":["%s"],"FNumber":["%s"],"ISO":["%d"],"DateTimeOriginal":["%s"],"CreateDate":["%s"],"FocalLength":["%d"],"LensModel":["%s"],"ColorSpace":["1"],"Flash":["%d"]},'
                .'"IPTC":{"ObjectName":["%s"],"Keywords":[%s],"By-line":["%s"],"City":["%s"],"Country-PrimaryLocationName":["%s"],"Caption-Abstract":["%s"],"CopyrightNotice":["%s"]},'
                .'%s,"XMP-xmp":{"CreateDate":["%s"],"Rating":["%d"]},'
                .'"GPS":{"GPSLatitude":["%s"],"GPSLongitude":["%s"],"GPSAltitude":["%d"]},'
                .'"Composite":{"GPSPosition":["%s %s"],"ImageSize":["%d %d"],"Megapixels":["%s"],"Aperture":["%s"]}}',
                $facts['type'], $facts['mime'], $facts['width'], $facts['height'],
                $facts['make'], $facts['model'], [1, 1, 1, 6, 8][mt_rand(0, 4)], self::SOFTWARE[mt_rand(0, 4)], $credit, $credit,
                ['0.001', '0.002', '0.004', '0.008', '0.0167', '0.0333', '0.5'][mt_rand(0, 6)], $aperture = ['1.4', '2', '2.8', '4', '5.6', '8', '11'][mt_rand(0, 6)], $facts['iso'], $facts['shot'], $facts['shot'], [24, 35, 50, 85, 135, 200][mt_rand(0, 5)], self::LENSES[mt_rand(0, 4)], [0, 16, 9][mt_rand(0, 2)],
                $title, $keywords, $credit, $facts['city'], $facts['country'], $facts['caption'], $credit,
                $dc, $facts['shot'], mt_rand(0, 5),
                $facts['lat'], $facts['lon'], mt_rand(0, 2500),
                $facts['lat'], $facts['lon'], $facts['width'], $facts['height'], round($facts['width'] * $facts['height'] / 1_000_000, 1), $aperture,
            ),
            Skeleton::FAMILY_VIDEO => sprintf(
                '{"File":{"FileType":["%s"],"MIMEType":["%s"]},'
                .'"QuickTime":{"Duration":["%s"],"ImageWidth":["%d"],"ImageHeight":["%d"],"VideoFrameRate":["%s"],"CompressorID":["%s"],"AudioChannels":["2"],"AudioSampleRate":["48000"],"CreateDate":["%s"],"Title":["%s"],"Artist":["%s"]},'
                .'"Composite":{"Duration":["%s"],"ImageSize":["%d %d"],"AvgBitrate":["%d"],"Rotation":["0"]},%s}',
                $facts['type'], $facts['mime'],
                $facts['duration'], $facts['width'], $facts['height'], ['24', '25', '29.97', '50', '60'][mt_rand(0, 4)], ['avc1', 'hvc1', 'apch'][mt_rand(0, 2)], $facts['shot'], $title, $credit,
                $facts['duration'], $facts['width'], $facts['height'], mt_rand(2, 40) * 1_000_000, $dc,
            ),
            Skeleton::FAMILY_DOCUMENT => sprintf(
                '{"File":{"FileType":["%s"],"MIMEType":["%s"]},'
                .'"PDF":{"PDFVersion":["1.%d"],"PageCount":["%d"],"Title":["%s"],"Author":["%s"],"Creator":["Adobe InDesign 19.0"],"Producer":["Adobe PDF Library 17.0"],"CreateDate":["%s"],"Keywords":["%s"],"Linearized":["%s"]},%s}',
                $facts['type'], $facts['mime'],
                mt_rand(4, 7), mt_rand(1, 240), $title, $credit, $facts['shot'], implode(', ', $facts['keywords']), mt_rand(0, 1) ? 'true' : 'false', $dc,
            ),
            default => sprintf(
                '{"File":{"FileType":["%s"],"MIMEType":["%s"]},'
                .'"MPEG":{"AudioBitrate":["%d"],"SampleRate":["%d"],"ChannelMode":["%d"]},'
                .'"ID3":{"Title":["%s"],"Artist":["%s"],"Album":["%s"],"Year":["%s"],"Genre":["%s"],"Track":["%d"]},'
                .'"Composite":{"Duration":["%s"]}}',
                $facts['type'], $facts['mime'],
                [128000, 192000, 256000, 320000][mt_rand(0, 3)], [44100, 48000][mt_rand(0, 1)], mt_rand(0, 3),
                $title, $credit, $facts['city'], substr($facts['shot'], 0, 4), self::GENRES[mt_rand(0, 5)], mt_rand(1, 20),
                $facts['duration'],
            ),
        };
    }
}
