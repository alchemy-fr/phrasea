<?php

declare(strict_types=1);

namespace App\PerfDataset;

/**
 * Writes one part of the dump: the assets of a range of indexes with their files, metadata,
 * collection links, attributes and renditions.
 *
 * This is the hot path: rows are concatenated by hand in the column order of
 * DatasetSchema, and every generated value is safe for the COPY text format by
 * construction, so nothing is escaped here. A part only depends on the configuration and on
 * its number, never on the other parts.
 */
final class AssetPartGenerator
{
    private const int BATCH = 1000;

    private const array LOCALE_ODDS = ['en' => 100, 'fr' => 60, 'de' => 20];

    private const array FILE_TYPES = [
        Skeleton::FAMILY_IMAGE => [['image/jpeg', 'jpg', 'JPEG'], ['image/jpeg', 'jpg', 'JPEG'], ['image/jpeg', 'jpg', 'JPEG'], ['image/jpeg', 'jpg', 'JPEG'], ['image/png', 'png', 'PNG'], ['image/tiff', 'tif', 'TIFF'], ['image/webp', 'webp', 'WEBP'], ['image/x-adobe-dng', 'dng', 'DNG']],
        Skeleton::FAMILY_VIDEO => [['video/mp4', 'mp4', 'MP4'], ['video/mp4', 'mp4', 'MP4'], ['video/mp4', 'mp4', 'MP4'], ['video/quicktime', 'mov', 'MOV'], ['video/x-matroska', 'mkv', 'MKV']],
        Skeleton::FAMILY_DOCUMENT => [['application/pdf', 'pdf', 'PDF'], ['application/pdf', 'pdf', 'PDF'], ['application/pdf', 'pdf', 'PDF'], ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx', 'DOCX'], ['text/plain', 'txt', 'TXT']],
        Skeleton::FAMILY_AUDIO => [['audio/mpeg', 'mp3', 'MP3'], ['audio/mpeg', 'mp3', 'MP3'], ['audio/wav', 'wav', 'WAV'], ['audio/flac', 'flac', 'FLAC']],
    ];

    private const array DIMENSIONS = [[6000, 4000], [8192, 5464], [4000, 6000], [3000, 3000], [1920, 1080], [4032, 3024], [7952, 5304], [3840, 2160], [1280, 720]];

    /**
     * Renditions written besides the source, by number of renditions per asset.
     */
    private const array RENDITION_PLANS = [1 => [], 2 => ['thumbnail'], 3 => ['thumbnail', 'preview'], 4 => ['thumbnail', 'preview', 'main']];

    private readonly Vocabulary $vocabulary;

    public function __construct(private readonly Skeleton $skeleton)
    {
        $this->vocabulary = Vocabulary::get();
    }

    /**
     * @return array<string, int> rows written, by table
     */
    public function generate(int $part, string $directory): array
    {
        $skeleton = $this->skeleton;
        $config = $skeleton->config;
        $ids = $skeleton->ids;
        $vocabulary = $this->vocabulary;

        $from = $part * $config->partSize;
        $to = min($config->assets, $from + $config->partSize);
        $writer = new CopyWriter($directory.'/'.$config->partFile($part), $config->gzipLevel);
        $writer->comment(sprintf('assets %d to %d', $from, $to - 1));

        // One random stream per part: a seed per asset would only have 32 bits, and give twin assets
        mt_srand(($config->seed * 7919 + $part * 104729 + 17) & 0x7FFFFFFF);

        $pAsset = $ids->prefix(Ids::ASSET);
        $pFile = $ids->prefix(Ids::FILE);
        $pMetadata = $ids->prefix(Ids::FILE_METADATA);
        $pOverridden = $ids->prefix(Ids::FILE_OVERRIDDEN_METADATA);
        $pAnalysis = $ids->prefix(Ids::FILE_ANALYSIS);
        $pAttribute = $ids->prefix(Ids::ATTRIBUTE);
        $pRendition = $ids->prefix(Ids::ASSET_RENDITION);
        $pLink = $ids->prefix(Ids::COLLECTION_ASSET);
        $pStory = $ids->prefix(Ids::STORY_COLLECTION);
        $pDoc = $ids->prefix(Ids::DOC_UNIQUE);
        $zero = Ids::ZERO_ROW;
        $rows = [];
        for ($r = 0; $r < 256; ++$r) {
            $rows[] = sprintf('%012x', $r);
        }

        $workspaceId = $skeleton->workspaceId;
        $userIds = $skeleton->userIds;
        $userCount = count($userIds);
        $assets = $config->assets;
        $startAt = $config->startAt();
        $span = $config->endAt - $startAt - 86400;
        $storyEvery = $config->storyEvery;
        $metadataOdds = (int) round($config->metadataRatio * 10000);
        $tier = $config->tier;
        $analysisOdds = [DatasetConfig::TIER_LEAN => 2, DatasetConfig::TIER_STANDARD => 20, DatasetConfig::TIER_RICH => 100][$tier];
        $salt = $config->seed.':a:';

        $collections = $skeleton->collections;
        $collectionCount = count($collections);
        $cursor = 0;
        while ($cursor < $collectionCount - 1 && $from >= $collections[$cursor]['end']) {
            ++$cursor;
        }

        $assetDefinitions = [];
        $storyDefinitions = [];
        foreach ($skeleton->definitions as $definition) {
            if ($definition['tier'] > $tier) {
                continue;
            }
            $definition['fill'] = $definition['fillFromName'] ? 1000 : (int) round($definition['fill'] * $config->attributeFill);
            $definition['entities'] = null !== $definition['list'] ? $skeleton->entityIds[$definition['list']] : null;
            if ($definition['target'] & Skeleton::TARGET_ASSET) {
                $assetDefinitions[] = $definition;
            }
            if ($definition['target'] & Skeleton::TARGET_STORY) {
                $storyDefinitions[] = $definition;
            }
        }

        $renditionIds = $skeleton->renditions;
        $plan = self::RENDITION_PLANS[max(1, min(4, $config->renditions))];
        $initialTail = "\t3\t\\N\t\\N\t\\N\t0\t1\t";
        $end = "\tf\t\\N\tf\t\\N\n";

        $counts = ['collection' => 0, 'file_metadata' => 0, 'file_overridden_metadata' => 0, 'file_analysis' => 0, 'file' => 0, 'asset' => 0, 'collection_asset' => 0, 'attribute' => 0, 'asset_rendition' => 0];
        $buffers = array_fill_keys(array_keys($counts), '');

        for ($i = $from; $i < $to; ++$i) {
            $mid = Ids::mid($i);
            $assetId = $pAsset.$mid.$zero;
            $time = $startAt + intdiv($i * $span, $assets);
            $ts = gmdate('Y-m-d H:i:s', $time);
            $hash = crc32($salt.$i);

            while ($cursor < $collectionCount - 1 && $i >= $collections[$cursor]['end']) {
                ++$cursor;
            }
            $collection = $collections[$cursor];
            $inCollection = $hash % 100 >= 3;

            $roll = ($hash >> 8) % 100;
            $privacy = match (true) {
                $roll < 80 => 0,
                $roll < 85 => 1,
                $roll < 92 => 2,
                $roll < 95 => 3,
                $roll < 98 => 4,
                default => 5,
            };
            // A few users own most of the assets
            $o = ($hash >> 16) & 0xFFFF;
            $ownerId = $userIds[intdiv(($o * $o >> 16) * $userCount, 65536)];
            $status = match (($hash >> 4) % 200) {
                0 => 1,
                1 => 2,
                default => 0,
            };
            $deletedAt = ($inCollection && $collection['deleted']) || 5 === $hash % 97 ? $ts : '\\N';
            $locale = ['en', 'en', 'en', 'en', 'en', 'en', 'en', 'fr', 'fr', 'de'][mt_rand(0, 9)];
            $isStory = 0 === $i % $storyEvery;

            $title = $vocabulary->title($locale);
            $keywords = [$vocabulary->keyword(), $vocabulary->keyword()];
            for ($k = mt_rand(0, 4); $k > 0; --$k) {
                $keywords[] = $vocabulary->keyword();
            }
            $keywords = array_values(array_unique($keywords));
            $shotTime = $time - mt_rand(0, 2_592_000);
            $shotAtom = gmdate('Y-m-d\TH:i:s', $shotTime).'+00:00';
            $credit = $vocabulary->person();
            $country = Vocabulary::COUNTRIES[mt_rand(0, 39)];
            $city = ucfirst($vocabulary->keywords[mt_rand(0, 799)]);
            $lat = round($country[1] + mt_rand(-300, 300) / 100, 5);
            $lon = round($country[2] + mt_rand(-300, 300) / 100, 5);
            $camera = Vocabulary::CAMERAS[mt_rand(0, 15)];
            $iso = [100, 200, 400, 800, 1600, 3200, 6400][mt_rand(0, 6)];
            $width = $height = $size = 0;
            $duration = 0.0;
            $family = 0;
            $sourceId = '\\N';
            $storyCollectionId = '\\N';

            if ($isStory) {
                $storyCollectionId = $pStory.$mid.$zero;
                $buffers['collection'] .= "$storyCollectionId\t\\N\t$workspaceId\t\\N\t$ownerId\t$ts\t$ts\t$locale\t$privacy\t\\N\t$deletedAt\t[]\t\\N\t\\N\t\\N\n";
                ++$counts['collection'];
                $writer->statement(sprintf('UPDATE "collection" SET "story_asset_id" = \'%s\' WHERE "id" = \'%s\'', $assetId, $storyCollectionId));
                $definitions = $storyDefinitions;
            } else {
                $family = $skeleton->familyOf($i);
                $types = self::FILE_TYPES[$family];
                [$mime, $extension, $fileType] = $types[mt_rand(0, count($types) - 1)];
                [$width, $height] = self::DIMENSIONS[mt_rand(0, Skeleton::FAMILY_VIDEO === $family ? 8 : 6)];
                $size = Skeleton::FAMILY_VIDEO === $family ? mt_rand(2_000_000, 4_000_000_000) : mt_rand(40_000, 45_000_000);
                $duration = mt_rand(30, 72000) / 10;
                $sourceId = $pFile.$mid.$zero;
                $datePath = strtr(substr($ts, 0, 10), '-', '/');

                $metadataId = '\\N';
                if (mt_rand(0, 9999) < $metadataOdds) {
                    $metadataId = $pMetadata.$mid.$zero;
                    $buffers['file_metadata'] .= $metadataId."\t".MetadataTemplates::build($family, [
                        'mime' => $mime, 'type' => $fileType, 'width' => $width, 'height' => $height, 'title' => $title, 'keywords' => $keywords,
                        'shot' => strtr(substr($shotAtom, 0, 10), '-', ':').' '.substr($shotAtom, 11, 8), 'credit' => $credit, 'city' => $city, 'country' => $country[0],
                        'lat' => $lat, 'lon' => $lon, 'make' => $camera[0], 'model' => $camera[1], 'iso' => $iso, 'duration' => $duration,
                        'caption' => ucfirst($vocabulary->words($locale, mt_rand(6, 20))),
                    ])."\t$ts\t$ts\n";
                    ++$counts['file_metadata'];
                }

                $overriddenId = '\\N';
                if (101 === $i % 200) {
                    $overriddenId = $pOverridden.$mid.$zero;
                    $buffers['file_overridden_metadata'] .= $overriddenId."\t".sprintf('{"XMP-dc":{"Title":["%s"]},"IPTC":{"By-line":["%s"]}}', $vocabulary->title($locale), $vocabulary->person())."\t$ts\t$ts\n";
                    ++$counts['file_overridden_metadata'];
                }

                $analysisId = $analyzedAt = $accepted = '\\N';
                if (mt_rand(0, 999) < $analysisOdds) {
                    $analysisId = $pAnalysis.$mid.$zero;
                    $analyzedAt = $ts;
                    [$analysisStatus, $accepted, $message] = [['success', 't', '\\N'], ['success', 't', '\\N'], ['success', 't', '\\N'], ['success', 't', '\\N'], ['skipped', 't', '\\N'], ['bypassed', 't', 'Bypassed by an operator'], ['failed', 'f', 'Analyzer timed out']][mt_rand(0, 6)];
                    $buffers['file_analysis'] .= $analysisId."\t$analysisStatus\t".md5($analysisId)."\t$message\t".('f' === $accepted ? '[{"name":"checksum","output":{"data":[],"messages":["Analyzer timed out"]},"actions":["quarantine"]}]' : sprintf('[{"name":"checksum","output":{"data":{"sha256":"%s"},"messages":[]},"actions":[]},{"name":"doc_unique_id","output":{"data":{"found":%s},"messages":[]},"actions":[]}]', md5($analysisId).md5($mid), mt_rand(0, 1) ? 'true' : 'false'))."\t$ts\n";
                    ++$counts['file_analysis'];
                }

                $digest = md5($sourceId);
                $checksum = substr($mid, 0, 4).substr($mid, 6, 3).substr($mid, 11, 3).$digest.substr($digest, 0, 22);
                $originalName = mt_rand(0, 9) < 3 ? sprintf('IMG_%05d.%s', mt_rand(0, 99999), strtoupper($extension)) : strtr($title, ' ', '-').'.'.$extension;
                $docId = 0 === mt_rand(0, 4) ? $pDoc.$mid.$zero : '\\N';
                $expectedChecksum = 0 === mt_rand(0, 19) ? 'sha256:'.$checksum : '\\N';
                if (0 === mt_rand(0, 199)) {
                    $storage = 'url';
                    $path = "https://cdn.example.org/perf/$datePath/$sourceId.$extension";
                } else {
                    $storage = 's3_main';
                    $path = "files/$workspaceId/$datePath/".substr($sourceId, 0, 2).'/'.substr($sourceId, 2, 2)."/$sourceId.$extension";
                }
                $detectedType = mt_rand(0, 9) ? $mime : '\\N';
                $buffers['file'] .= "$sourceId\t$workspaceId\t$mime\t$size\t$checksum\t$path\t$ts\t$ts\t$storage\t\\N\tt\t$originalName\t$extension\t$metadataId\t$docId\t$overriddenId\t$analysisId\t$analyzedAt\t$accepted\tf\t$detectedType\tf\t$expectedChecksum\n";
                ++$counts['file'];
                $definitions = $assetDefinitions;
            }

            $referenceId = $inCollection ? $collection['id'] : '\\N';
            $updatedAt = 0 === mt_rand(0, 6) ? gmdate('Y-m-d H:i:s', min($config->endAt, $time + mt_rand(60, 8_000_000))) : $ts;
            $key = 0 === mt_rand(0, 9) ? 'perf-asset-'.$i : '\\N';
            $extraMetadata = 0 === mt_rand(0, 19) ? '{"batch":"B'.intdiv($i, 500).'"}' : '\\N';
            $trackingId = 0 === mt_rand(0, 9) ? 'trk-'.$i : '\\N';
            $externalId = 0 === mt_rand(0, 19) ? 'ext-'.$i : '\\N';
            $roi = Skeleton::FAMILY_IMAGE === $family && 0 === mt_rand(0, 49) ? sprintf('{"crop":{"x":0.%d,"y":0.%d,"w":0.%d,"h":0.%d}}', mt_rand(1, 4), mt_rand(1, 4), mt_rand(3, 5), mt_rand(3, 5)) : '\\N';
            $buffers['asset'] .= "$assetId\t$storyCollectionId\t$referenceId\t$sourceId\t$workspaceId\t$ownerId\t$ts\t$updatedAt\t$locale\t$privacy\t$key\t$updatedAt\t".mt_rand(0, 999999)."\t".($i % 20)."\t[]\t$extraMetadata\t$deletedAt\t$trackingId\t$externalId\t$status\t$roi\n";
            ++$counts['asset'];

            if ($inCollection) {
                $buffers['collection_asset'] .= $pLink.$mid.$zero."\t".$collection['id']."\t$assetId\t$ts\t\\N\t".($i - $collection['start'])."\n";
                ++$counts['collection_asset'];
            }
            if (0 === mt_rand(0, 9)) {
                $other = $collections[mt_rand(0, $collectionCount - 1)];
                if ($other['id'] !== $referenceId) {
                    $buffers['collection_asset'] .= $pLink.$mid.$rows[1]."\t".$other['id']."\t$assetId\t$ts\t".(mt_rand(0, 4) ? '\\N' : '{"pinned":true}')."\t$i\n";
                    ++$counts['collection_asset'];
                }
            }
            $storyIndex = $i - $i % $storyEvery;
            if (!$isStory && $i - $storyIndex <= 12 && $i - $storyIndex <= $skeleton->storySize($storyIndex)) {
                $buffers['collection_asset'] .= $pLink.$mid.$rows[2]."\t".$pStory.Ids::mid($storyIndex).$zero."\t$assetId\t$ts\t\\N\t".($i - $storyIndex - 1)."\n";
                ++$counts['collection_asset'];
            }

            $humanTail = "\t1\t\\N\t$ownerId\t\\N\t0\t1\t";
            $attributes = '';
            $row = 0;
            foreach ($definitions as $d) {
                if (!($d['families'] & $family) && !$isStory) {
                    continue;
                }
                if (mt_rand(0, 999) >= $d['fill']) {
                    if (null !== $d['fallback'] && mt_rand(0, 1)) {
                        // The value rendered from the fallback template, stored by the fallback task
                        foreach ($d['fallback'] as $fallbackLocale => $template) {
                            $attributes .= $pAttribute.$mid.$rows[$row++]."\t$assetId\t".$d['id']."\t$fallbackLocale\t".strtr($title, ' ', '-')."\t$ts\t$ts\t4\t\\N\t\\N\t\\N\t0\t1\t0".$end;
                        }
                    }
                    continue;
                }
                $head = "\t$assetId\t".$d['id']."\t";
                $tail = match ($d['origin']) {
                    1 => $humanTail,
                    3 => $initialTail,
                    default => "\t0\t".['openai', 'aws.rekognition', 'ai.describer'][mt_rand(0, 2)]."\t\\N\t{\"model\":\"v".mt_rand(1, 4)."\"}\t0\t0.".mt_rand(60, 99)."\t",
                };
                $kind = $d['kind'];

                if ($d['translatable']) {
                    foreach (self::LOCALE_ODDS as $textLocale => $odds) {
                        if (mt_rand(0, 99) < $odds) {
                            $attributes .= $pAttribute.$mid.$rows[$row++].$head.$textLocale."\t".$this->text($kind, $textLocale)."\t$ts\t$updatedAt".$tail.'0'.$end;
                        }
                    }
                    continue;
                }

                $values = null;
                $value = '';
                $rowEnd = $end;
                switch ($kind) {
                    case 'title': $value = $title;
                        break;
                    case 'keywords': $values = $keywords;
                        break;
                    case 'entity':
                        $entities = $d['entities'];
                        $max = count($entities) - 1;
                        $pick = min(mt_rand(0, $max), mt_rand(0, $max));
                        if ($d['multiple']) {
                            $values = [];
                            for ($k = mt_rand(1, min($d['max'], $max + 1)); $k > 0; --$k) {
                                $values[] = $entities[($pick + $k * 7) % ($max + 1)];
                            }
                            $values = array_values(array_unique($values));
                        } else {
                            $value = $entities[$pick];
                        }
                        if ($d['annotations'] && mt_rand(0, 9) < 3) {
                            $rowEnd = "\tf\t".sprintf('[{"type":"target","x":0.%02d,"y":0.%02d}]', mt_rand(5, 95), mt_rand(5, 95))."\tf\t\\N\n";
                        }
                        break;
                    case 'shotDate': $value = $shotAtom;
                        break;
                    case 'rating': $value = (string) mt_rand(1, 5);
                        break;
                    case 'country': $value = $country[0];
                        break;
                    case 'city': $value = $city;
                        break;
                    case 'geo': $value = $lat.','.$lon;
                        break;
                    case 'credit': $value = $credit;
                        break;
                    case 'boolean': $value = (string) mt_rand(0, 1);
                        break;
                    case 'date': $value = gmdate('Y-m-d', $time + mt_rand(-200, 400) * 86400);
                        break;
                    case 'dateTime': $value = gmdate('Y-m-d\TH:i:s', $time + mt_rand(0, 8_000_000)).'+00:00';
                        break;
                    case 'duration': $value = (string) $duration;
                        break;
                    case 'filesize': $value = (string) $size;
                        break;
                    case 'color':
                        $values = [];
                        for ($k = mt_rand(1, $d['max']); $k > 0; --$k) {
                            $values[] = sprintf('#%06X', mt_rand(0, 0xFFFFFF));
                        }
                        break;
                    case 'reference': $value = sprintf('REF-%010d', $i);
                        break;
                    case 'json': $value = sprintf('{"codec":"%s","bitrate":%d,"tags":["%s","%s"]}', ['h264', 'hevc', 'prores', 'jpeg'][mt_rand(0, 3)], mt_rand(500, 40000), $keywords[0], $keywords[1] ?? $keywords[0]);
                        break;
                    case 'code': $value = sprintf('<iframe src="https://player.example.org/embed/%d" width="640" height="360"></iframe>', $i);
                        break;
                    case 'ip': $value = mt_rand(1, 223).'.'.mt_rand(0, 255).'.'.mt_rand(0, 255).'.'.mt_rand(1, 254);
                        break;
                    case 'privacy': $value = (string) mt_rand(0, 5);
                        break;
                    case 'legacyNumber':
                        if (0 === mt_rand(0, 4)) {
                            $value = 'n/a';
                            $rowEnd = "\tf\t\\N\tt\t\\N\n";
                        } else {
                            $value = (string) mt_rand(1, 99999);
                        }
                        break;
                    case 'pool': $value = $d['pool'][mt_rand(0, count($d['pool']) - 1)];
                        break;
                    case 'camera': $value = $camera[1];
                        break;
                    case 'iso': $value = (string) $iso;
                        break;
                    case 'width': $value = (string) $width;
                        break;
                    case 'height': $value = (string) $height;
                        break;
                    case 'altitude': $value = (string) mt_rand(0, 4000);
                        break;
                    default: $value = $this->text($kind, $locale);
                }

                if (null !== $values) {
                    foreach ($values as $position => $value) {
                        $attributes .= $pAttribute.$mid.$rows[$row++].$head."\\N\t$value\t$ts\t$updatedAt".$tail.$position.$rowEnd;
                    }
                    continue;
                }
                if ($end === $rowEnd && 0 === mt_rand(0, 99)) {
                    // Locked value
                    $rowEnd = "\tt\t\\N\tf\t\\N\n";
                }
                $attributes .= $pAttribute.$mid.$rows[$row++].$head."\\N\t$value\t$ts\t$updatedAt".$tail.'0'.$rowEnd;
                if (0 === $d['origin'] && 0 === mt_rand(0, 9)) {
                    // A machine suggestion waiting for review next to the accepted value
                    $attributes .= $pAttribute.$mid.$rows[$row++].$head."\\N\t".$this->text($kind, $locale)."\t$ts\t$ts\t0\topenai\t\\N\t\\N\t1\t0.5".mt_rand(0, 9)."\t0".$end;
                }
            }
            $buffers['attribute'] .= $attributes;
            $counts['attribute'] += $row;

            if ($isStory) {
                if ([] !== $plan) {
                    $fileId = $pFile.$mid.$rows[1];
                    $buffers['file'] .= $this->renditionFile($fileId, $workspaceId, 'image/webp', 'webp', mt_rand(20_000, 300_000), $ts, $mid);
                    $buffers['asset_rendition'] .= $pRendition.$mid.$rows[1]."\t".$renditionIds['storyContactSheet']."\t$assetId\t$fileId\t$ts\t$ts\t\\N\t".md5($fileId)."\t\\N\tf\tf\t\\N\t\\N\t\\N\n";
                    ++$counts['file'];
                    ++$counts['asset_rendition'];
                }
            } else {
                $buffers['asset_rendition'] .= $pRendition.$mid.$zero."\t".$renditionIds['source']."\t$assetId\t$sourceId\t$ts\t$ts\t\\N\t\\N\t\\N\tf\tf\t\\N\t\\N\t\\N\n";
                ++$counts['asset_rendition'];
                $r = 1;
                $keys = Skeleton::FAMILY_VIDEO === $family && 3 === count($plan) ? [...$plan, 'animatedThumbnail'] : $plan;
                foreach ($keys as $renditionKey) {
                    [$renditionMime, $renditionExtension] = match (true) {
                        'main' !== $renditionKey && ('preview' !== $renditionKey || Skeleton::FAMILY_VIDEO !== $family && Skeleton::FAMILY_AUDIO !== $family) => ['image/webp', 'webp'],
                        Skeleton::FAMILY_VIDEO === $family => ['video/mp4', 'mp4'],
                        Skeleton::FAMILY_AUDIO === $family => ['audio/mpeg', 'mp3'],
                        Skeleton::FAMILY_DOCUMENT === $family => ['application/pdf', 'pdf'],
                        default => ['image/jpeg', 'jpg'],
                    };
                    $renditionId = $pRendition.$mid.$rows[$r];
                    // One rendition out of a hundred is still being built: it has no file yet
                    if (0 === mt_rand(0, 99)) {
                        $buffers['asset_rendition'] .= "$renditionId\t".$renditionIds[$renditionKey]."\t$assetId\t\\N\t$ts\t$ts\t\\N\t\\N\t\\N\tf\tf\t\\N\t\\N\t\\N\n";
                    } else {
                        $fileId = $pFile.$mid.$rows[$r];
                        $buffers['file'] .= $this->renditionFile($fileId, $workspaceId, $renditionMime, $renditionExtension, 'thumbnail' === $renditionKey ? mt_rand(4_000, 60_000) : mt_rand(60_000, 6_000_000), $ts, $mid);
                        ++$counts['file'];
                        $flags = match (mt_rand(0, 199)) {
                            0 => "t\tf",
                            1 => "f\tt",
                            default => "f\tf",
                        };
                        $buffers['asset_rendition'] .= "$renditionId\t".$renditionIds[$renditionKey]."\t$assetId\t$fileId\t$ts\t$ts\t".(mt_rand(0, 19) ? '\\N' : 'f')."\t".md5($fileId)."\t".(mt_rand(0, 99) ? '\\N' : '[["image",0,"stamp","'.md5($renditionKey).'"]]')."\t$flags\t\\N\t\\N\t".(mt_rand(0, 49) ? '\\N' : '{"write_metadata":true,"source_rendition_id":"'.$pRendition.$mid.$zero.'"}')."\n";
                    }
                    ++$counts['asset_rendition'];
                    ++$r;
                }
                if (7 === $i % 500) {
                    // A rendition made on demand, outside the definitions of the workspace
                    $fileId = $pFile.$mid.$rows[9];
                    $buffers['file'] .= $this->renditionFile($fileId, $workspaceId, 'image/jpeg', 'jpg', mt_rand(60_000, 900_000), $ts, $mid);
                    ++$counts['file'];
                    $buffers['asset_rendition'] .= $pRendition.$mid.$rows[9]."\t\\N\t$assetId\t$fileId\t$ts\t$ts\t\\N\t".md5($fileId)."\t".(7 === $i % 1000 ? '[["image",0,"stamp","'.md5($assetId).'"]]' : '\\N')."\tf\tf\texport-web\tresize: { width: 1600 }\t".(7 === $i % 1000 ? '{"write_metadata":true}' : '\\N')."\n";
                    ++$counts['asset_rendition'];
                }
            }

            if (0 === ($i + 1) % self::BATCH) {
                foreach ($buffers as $table => $lines) {
                    if ('' !== $lines) {
                        $writer->lines($table, $lines, 0);
                        $buffers[$table] = '';
                    }
                }
                $writer->flush();
            }
        }

        foreach ($buffers as $table => $lines) {
            if ('' !== $lines) {
                $writer->lines($table, $lines, 0);
            }
        }
        $writer->close();

        return $counts;
    }

    private function renditionFile(string $fileId, string $workspaceId, string $mime, string $extension, int $size, string $ts, string $mid): string
    {
        $digest = md5($fileId);
        $checksum = substr($mid, 0, 4).substr($mid, 6, 3).substr($mid, 11, 3).$digest.substr($digest, 0, 22);
        $path = "files/$workspaceId/".strtr(substr($ts, 0, 10), '-', '/').'/'.substr($fileId, 0, 2).'/'.substr($fileId, 2, 2)."/$fileId.$extension";

        return "$fileId\t$workspaceId\t$mime\t$size\t$checksum\t$path\t$ts\t$ts\ts3_main\t\\N\tt\t\\N\t$extension\t\\N\t\\N\t\\N\t\\N\t\\N\t\\N\tf\t$mime\tf\t\\N\n";
    }

    /**
     * Text of a locale-aware attribute. Line breaks are written as the COPY escape.
     */
    private function text(string $kind, string $locale): string
    {
        $vocabulary = $this->vocabulary;

        return match ($kind) {
            'title' => $vocabulary->title($locale),
            'longText' => $vocabulary->sentences($locale, mt_rand(20, 120)),
            'html' => '<p>'.$vocabulary->sentences($locale, mt_rand(15, 60)).'</p><ul><li>'.$vocabulary->words($locale, 4).'</li><li><strong>'.$vocabulary->words($locale, 3).'</strong></li></ul>',
            'vtt' => 'WEBVTT\\n\\n00:00.000 --> 00:04.000\\n'.$vocabulary->words($locale, mt_rand(4, 10)).'\\n\\n00:04.000 --> 00:09.500\\n'.$vocabulary->words($locale, mt_rand(4, 10)).'\\n\\n00:09.500 --> 00:15.000\\n'.$vocabulary->words($locale, mt_rand(4, 10)),
            default => ucfirst($vocabulary->words($locale, mt_rand(2, 9))),
        };
    }
}
