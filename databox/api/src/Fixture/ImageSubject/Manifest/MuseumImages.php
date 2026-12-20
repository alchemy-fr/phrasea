<?php

declare(strict_types=1);

namespace App\Fixture\ImageSubject\Manifest;

/**
 * Images of the "museum" theme of the fixtures bucket (specimen photos of the Fernhollow Museum), keyed by
 * "<orientation>/<variant>": see ImageSubjectCatalog.
 */
final class MuseumImages
{
    public const array IMAGES = [
        'landscape/1' => [
            'size' => [2000, 1501],
            'subjects' => [
                ['label' => 'owl', 'box' => [0.37, 0.15, 0.55, 0.85]],
                ['label' => 'eyes', 'box' => [0.51, 0.23, 0.22, 0.08]],
                ['label' => 'beak', 'box' => [0.6, 0.3, 0.05, 0.15]],
                ['label' => 'hillside', 'box' => [0.0, 0.33, 0.4, 0.67]],
            ],
        ],
        'landscape/2' => [
            'size' => [2000, 1333],
            'subjects' => [
                ['label' => 'sundew', 'box' => [0.4, 0.26, 0.29, 0.38]],
                ['label' => 'small sundew', 'box' => [0.19, 0.33, 0.25, 0.42]],
                ['label' => 'stem', 'box' => [0.37, 0.6, 0.13, 0.4]],
                ['label' => 'sundew rosette', 'box' => [0.68, 0.56, 0.3, 0.44]],
            ],
        ],
        'landscape/3' => [
            'size' => [2000, 1500],
            'subjects' => [
                ['label' => 'venus flytrap', 'box' => [0.05, 0.1, 0.95, 0.86]],
                ['label' => 'flower pot', 'box' => [0.19, 0.3, 0.78, 0.7]],
                ['label' => 'trap', 'box' => [0.33, 0.73, 0.31, 0.23]],
                ['label' => 'potting soil', 'box' => [0.3, 0.3, 0.62, 0.5]],
            ],
        ],
        'landscape/4' => [
            'size' => [2000, 1559],
            'subjects' => [
                ['label' => 'quartz crystals', 'box' => [0.12, 0.06, 0.83, 0.76]],
                ['label' => 'pyrite', 'box' => [0.04, 0.43, 0.7, 0.53]],
                ['label' => 'rock matrix', 'box' => [0.37, 0.15, 0.24, 0.25]],
            ],
        ],
        'landscape/5' => [
            'size' => [2000, 1426],
            'subjects' => [
                ['label' => 'malachite', 'box' => [0.03, 0.06, 0.94, 0.9]],
                ['label' => 'specimen label', 'box' => [0.24, 0.62, 0.13, 0.18]],
                ['label' => 'rock matrix', 'box' => [0.35, 0.66, 0.4, 0.29]],
            ],
        ],
        'landscape/6' => [
            'size' => [2000, 1328],
            'subjects' => [
                ['label' => 'stag beetle', 'box' => [0.26, 0.02, 0.34, 0.94]],
                ['label' => 'mandibles', 'box' => [0.34, 0.02, 0.16, 0.28]],
                ['label' => 'elytra', 'box' => [0.35, 0.5, 0.14, 0.3]],
                ['label' => 'scale bar', 'box' => [0.89, 0.0, 0.11, 1.0]],
            ],
        ],
        'landscape/7' => [
            'size' => [2000, 1500],
            'subjects' => [
                ['label' => 'bee orchid', 'box' => [0.3, 0.16, 0.54, 0.6]],
                ['label' => 'lip', 'box' => [0.33, 0.4, 0.24, 0.33]],
                ['label' => 'pink sepal', 'box' => [0.54, 0.35, 0.3, 0.41]],
                ['label' => 'stem', 'box' => [0.51, 0.0, 0.09, 1.0]],
            ],
        ],
        'landscape/8' => [
            'size' => [2000, 1500],
            'subjects' => [
                ['label' => 'orchid', 'box' => [0.3, 0.06, 0.57, 0.84]],
                ['label' => 'flower', 'box' => [0.52, 0.06, 0.12, 0.16]],
                ['label' => 'stem', 'box' => [0.27, 0.0, 0.25, 0.3]],
                ['label' => 'grass blade', 'box' => [0.0, 0.15, 0.23, 0.85]],
            ],
        ],
        'landscape/9' => [
            'size' => [2000, 1328],
            'subjects' => [
                ['label' => 'rhinoceros beetle', 'box' => [0.16, 0.01, 0.62, 0.96]],
                ['label' => 'horns', 'box' => [0.31, 0.01, 0.25, 0.35]],
                ['label' => 'elytra', 'box' => [0.31, 0.5, 0.24, 0.41]],
                ['label' => 'scale bar', 'box' => [0.94, 0.06, 0.06, 0.88]],
            ],
        ],
        'landscape/10' => [
            'size' => [2000, 1328],
            'subjects' => [
                ['label' => 'longhorn beetle', 'box' => [0.01, 0.04, 0.92, 0.89]],
                ['label' => 'elytra', 'box' => [0.13, 0.31, 0.68, 0.18]],
                ['label' => 'hind wings', 'box' => [0.06, 0.41, 0.84, 0.22]],
                ['label' => 'antennae', 'box' => [0.01, 0.04, 0.92, 0.21]],
            ],
        ],
        'landscape/11' => [
            'size' => [2000, 985],
            'subjects' => [
                ['label' => 'stag beetle', 'box' => [0.03, 0.14, 0.95, 0.79]],
                ['label' => 'elytra', 'box' => [0.57, 0.23, 0.41, 0.51]],
                ['label' => 'thorax', 'box' => [0.42, 0.27, 0.16, 0.41]],
                ['label' => 'mandibles', 'box' => [0.03, 0.25, 0.28, 0.44]],
            ],
        ],
        'landscape/12' => [
            'size' => [2000, 1355],
            'subjects' => [
                ['label' => 'slipper orchid', 'box' => [0.3, 0.15, 0.42, 0.74]],
                ['label' => 'yellow pouch', 'box' => [0.45, 0.53, 0.14, 0.18]],
                ['label' => 'leaf', 'box' => [0.34, 0.05, 0.18, 0.57]],
                ['label' => 'serrated leaves', 'box' => [0.0, 0.74, 0.3, 0.26]],
            ],
        ],
        'landscape/13' => [
            'size' => [2000, 1500],
            'subjects' => [
                ['label' => 'fern', 'box' => [0.0, 0.03, 1.0, 0.97]],
                ['label' => 'frond', 'box' => [0.25, 0.31, 0.25, 0.69]],
                ['label' => 'withered frond', 'box' => [0.45, 0.03, 0.11, 0.12]],
                ['label' => 'rock wall', 'box' => [0.78, 0.48, 0.22, 0.52]],
            ],
        ],
        'landscape/14' => [
            'size' => [2000, 1328],
            'subjects' => [
                ['label' => 'leaf beetle', 'box' => [0.16, 0.02, 0.6, 0.94]],
                ['label' => 'elytra', 'box' => [0.29, 0.21, 0.27, 0.64]],
                ['label' => 'hind legs', 'box' => [0.18, 0.48, 0.48, 0.48]],
                ['label' => 'scale bar', 'box' => [0.92, 0.09, 0.08, 0.82]],
            ],
        ],
        'landscape/15' => [
            'size' => [2000, 1333],
            'subjects' => [
                ['label' => 'scarab beetle', 'box' => [0.09, 0.0, 0.8, 1.0]],
                ['label' => 'elytra', 'box' => [0.15, 0.16, 0.5, 0.68]],
                ['label' => 'thorax', 'box' => [0.64, 0.2, 0.2, 0.55]],
                ['label' => 'head', 'box' => [0.78, 0.31, 0.11, 0.25]],
            ],
        ],
        'landscape/16' => [
            'size' => [2000, 1328],
            'subjects' => [
                ['label' => 'dung beetle', 'box' => [0.01, 0.01, 0.88, 0.95]],
                ['label' => 'elytra', 'box' => [0.24, 0.41, 0.45, 0.55]],
                ['label' => 'thorax', 'box' => [0.24, 0.15, 0.43, 0.29]],
                ['label' => 'scale bar', 'box' => [0.91, 0.03, 0.09, 0.93]],
            ],
        ],
        'landscape/17' => [
            'size' => [2000, 1500],
            'subjects' => [
                ['label' => 'fern', 'box' => [0.1, 0.05, 0.82, 0.82]],
                ['label' => 'frond', 'box' => [0.1, 0.1, 0.21, 0.5]],
                ['label' => 'stone', 'box' => [0.58, 0.6, 0.42, 0.4]],
                ['label' => 'grass tuft', 'box' => [0.0, 0.86, 0.17, 0.14]],
            ],
        ],
        'landscape/18' => [
            'size' => [2000, 1333],
            'subjects' => [
                ['label' => 'fern', 'box' => [0.24, 0.13, 0.54, 0.87]],
                ['label' => 'small fern', 'box' => [0.04, 0.35, 0.24, 0.4]],
                ['label' => 'fern sprig', 'box' => [0.74, 0.4, 0.15, 0.16]],
            ],
        ],
        'landscape/19' => [
            'size' => [2000, 1059],
            'subjects' => [
                ['label' => 'jewel beetle', 'box' => [0.09, 0.15, 0.84, 0.62]],
                ['label' => 'elytra', 'box' => [0.09, 0.2, 0.64, 0.49]],
                ['label' => 'thorax', 'box' => [0.72, 0.2, 0.15, 0.54]],
                ['label' => 'head', 'box' => [0.86, 0.33, 0.07, 0.29]],
            ],
        ],
        'landscape/20' => [
            'size' => [2000, 1328],
            'subjects' => [
                ['label' => 'rhinoceros beetle', 'box' => [0.03, 0.02, 0.94, 0.95]],
                ['label' => 'horns', 'box' => [0.4, 0.02, 0.23, 0.35]],
                ['label' => 'elytra', 'box' => [0.29, 0.45, 0.38, 0.38]],
                ['label' => 'hind wings', 'box' => [0.03, 0.53, 0.94, 0.19]],
            ],
        ],
        'landscape/21' => [
            'size' => [2000, 1328],
            'subjects' => [
                ['label' => 'stag beetle', 'box' => [0.27, 0.01, 0.35, 0.96]],
                ['label' => 'mandibles', 'box' => [0.38, 0.01, 0.15, 0.25]],
                ['label' => 'abdomen', 'box' => [0.38, 0.49, 0.14, 0.31]],
                ['label' => 'scale bar', 'box' => [0.89, 0.0, 0.11, 1.0]],
            ],
        ],
        'landscape/22' => [
            'size' => [2000, 1500],
            'subjects' => [
                ['label' => 'fern frond', 'box' => [0.27, 0.06, 0.51, 0.94]],
                ['label' => 'lichen', 'box' => [0.12, 0.23, 0.21, 0.35]],
                ['label' => 'dead leaf', 'box' => [0.61, 0.0, 0.39, 0.32]],
                ['label' => 'moss', 'box' => [0.55, 0.6, 0.45, 0.4]],
            ],
        ],
        'landscape/23' => [
            'size' => [2000, 1500],
            'subjects' => [
                ['label' => 'butterfly', 'box' => [0.47, 0.0, 0.53, 0.86]],
                ['label' => 'specimen label', 'box' => [0.01, 0.08, 0.6, 0.46]],
                ['label' => 'ruler', 'box' => [0.0, 0.89, 1.0, 0.11]],
                ['label' => 'antennae', 'box' => [0.29, 0.29, 0.23, 0.26]],
            ],
        ],
        'landscape/26' => [
            'size' => [2000, 1500],
            'subjects' => [
                ['label' => 'monarch butterfly', 'box' => [0.17, 0.04, 0.76, 0.68]],
                ['label' => 'forewing', 'box' => [0.55, 0.06, 0.38, 0.37]],
                ['label' => 'hindwing', 'box' => [0.22, 0.4, 0.31, 0.31]],
                ['label' => 'specimen label', 'box' => [0.38, 0.79, 0.24, 0.14]],
            ],
        ],
        'landscape/27' => [
            'size' => [2000, 1500],
            'subjects' => [
                ['label' => 'peacock butterfly', 'box' => [0.05, 0.1, 0.82, 0.74]],
                ['label' => 'eyespot', 'box' => [0.55, 0.53, 0.14, 0.18]],
                ['label' => 'antennae', 'box' => [0.47, 0.1, 0.16, 0.19]],
                ['label' => 'grass blade', 'box' => [0.75, 0.56, 0.25, 0.36]],
            ],
        ],
        'landscape/28' => [
            'size' => [2000, 1529],
            'subjects' => [
                ['label' => 'butterfly', 'box' => [0.04, 0.03, 0.89, 0.85]],
                ['label' => 'yellow flowers', 'box' => [0.5, 0.56, 0.5, 0.44]],
                ['label' => 'antennae', 'box' => [0.29, 0.02, 0.32, 0.24]],
                ['label' => 'flower buds', 'box' => [0.16, 0.23, 0.12, 0.12]],
            ],
        ],
        'landscape/31' => [
            'size' => [1681, 1151],
            'subjects' => [
                ['label' => 'monarch butterfly', 'box' => [0.03, 0.21, 0.66, 0.7]],
                ['label' => 'milkweed flowers', 'box' => [0.2, 0.0, 0.5, 0.46]],
                ['label' => 'leaf', 'box' => [0.66, 0.34, 0.34, 0.4]],
            ],
        ],
        'landscape/32' => [
            'size' => [1800, 1355],
            'subjects' => [
                ['label' => 'stag beetle', 'box' => [0.24, 0.41, 0.53, 0.39]],
                ['label' => 'mandibles', 'box' => [0.24, 0.47, 0.21, 0.32]],
                ['label' => 'seed head', 'box' => [0.69, 0.16, 0.13, 0.15]],
                ['label' => 'daisy', 'box' => [0.42, 0.19, 0.06, 0.1]],
            ],
        ],
        'landscape/33' => [
            'size' => [2000, 1393],
            'subjects' => [
                ['label' => 'beetle', 'box' => [0.07, 0.09, 0.86, 0.74]],
                ['label' => 'elytra', 'box' => [0.08, 0.21, 0.47, 0.44]],
                ['label' => 'thorax', 'box' => [0.53, 0.27, 0.28, 0.41]],
                ['label' => 'head', 'box' => [0.76, 0.4, 0.12, 0.2]],
            ],
        ],
        'landscape/36' => [
            'size' => [2000, 1360],
            'subjects' => [
                ['label' => 'rufous owl', 'box' => [0.12, 0.18, 0.25, 0.71]],
                ['label' => 'gray owl', 'box' => [0.67, 0.12, 0.25, 0.79]],
                ['label' => 'young owl', 'box' => [0.49, 0.15, 0.2, 0.58]],
                ['label' => 'branch', 'box' => [0.18, 0.65, 0.61, 0.25]],
            ],
        ],
        'landscape/37' => [
            'size' => [2000, 1333],
            'subjects' => [
                ['label' => 'owl', 'box' => [0.6, 0.27, 0.22, 0.39]],
                ['label' => 'tree branch', 'box' => [0.0, 0.33, 1.0, 0.62]],
                ['label' => 'head', 'box' => [0.6, 0.27, 0.17, 0.13]],
            ],
        ],
        'landscape/38' => [
            'size' => [2000, 1333],
            'subjects' => [
                ['label' => 'owl', 'box' => [0.37, 0.21, 0.36, 0.62]],
                ['label' => 'eyes', 'box' => [0.51, 0.29, 0.15, 0.05]],
                ['label' => 'concrete ledge', 'box' => [0.0, 0.79, 1.0, 0.21]],
                ['label' => 'concrete slab', 'box' => [0.0, 0.0, 1.0, 0.23]],
            ],
        ],
        'landscape/41' => [
            'size' => [2000, 1500],
            'subjects' => [
                ['label' => 'owl', 'box' => [0.0, 0.09, 0.87, 0.91]],
                ['label' => 'eyes', 'box' => [0.32, 0.39, 0.32, 0.13]],
                ['label' => 'beak', 'box' => [0.43, 0.52, 0.05, 0.19]],
            ],
        ],
        'landscape/42' => [
            'size' => [2000, 1333],
            'subjects' => [
                ['label' => 'owl', 'box' => [0.33, 0.1, 0.23, 0.73]],
                ['label' => 'eyes', 'box' => [0.43, 0.15, 0.1, 0.09]],
                ['label' => 'branch', 'box' => [0.0, 0.0, 1.0, 0.76]],
                ['label' => 'leaf', 'box' => [0.7, 0.47, 0.25, 0.33]],
            ],
        ],
        'portrait/2' => [
            'size' => [1588, 1687],
            'subjects' => [
                ['label' => 'mineral specimen', 'box' => [0.05, 0.05, 0.91, 0.91]],
                ['label' => 'quartz crystal', 'box' => [0.44, 0.3, 0.37, 0.09]],
                ['label' => 'pyrite', 'box' => [0.77, 0.42, 0.18, 0.14]],
            ],
        ],
        'portrait/3' => [
            'size' => [1500, 2000],
            'subjects' => [
                ['label' => 'amethyst geode', 'box' => [0.45, 0.11, 0.34, 0.69]],
                ['label' => 'pedestal', 'box' => [0.39, 0.75, 0.49, 0.24]],
                ['label' => 'information panel', 'box' => [0.12, 0.31, 0.26, 0.18]],
                ['label' => 'display case', 'box' => [0.0, 0.51, 0.48, 0.09]],
            ],
        ],
        'portrait/4' => [
            'size' => [1391, 2000],
            'subjects' => [
                ['label' => 'pressed plant', 'box' => [0.7, 0.04, 0.2, 0.24]],
                ['label' => 'herbarium label', 'box' => [0.57, 0.81, 0.43, 0.17]],
                ['label' => 'dried plant', 'box' => [0.71, 0.3, 0.19, 0.24]],
            ],
        ],
        'portrait/5' => [
            'size' => [1503, 2000],
            'subjects' => [
                ['label' => 'pressed orchid', 'box' => [0.3, 0.28, 0.31, 0.42]],
                ['label' => 'leaf', 'box' => [0.46, 0.28, 0.13, 0.18]],
                ['label' => 'flower', 'box' => [0.35, 0.28, 0.08, 0.08]],
                ['label' => 'color chart', 'box' => [0.92, 0.02, 0.07, 0.52]],
            ],
        ],
        'portrait/7' => [
            'size' => [1799, 2000],
            'subjects' => [
                ['label' => 'insect head', 'box' => [0.18, 0.22, 0.63, 0.62]],
                ['label' => 'mandibles', 'box' => [0.22, 0.37, 0.54, 0.48]],
                ['label' => 'mouthparts', 'box' => [0.48, 0.57, 0.1, 0.17]],
                ['label' => 'antenna', 'box' => [0.75, 0.48, 0.16, 0.04]],
            ],
        ],
        'portrait/8' => [
            'size' => [1692, 2000],
            'subjects' => [
                ['label' => 'beetle', 'box' => [0.26, 0.05, 0.45, 0.9]],
                ['label' => 'insect pin', 'box' => [0.0, 0.17, 1.0, 0.53]],
                ['label' => 'head', 'box' => [0.32, 0.06, 0.36, 0.11]],
                ['label' => 'antenna', 'box' => [0.22, 0.04, 0.11, 0.08]],
            ],
        ],
        'portrait/9' => [
            'size' => [1500, 2000],
            'subjects' => [
                ['label' => 'orchid spike', 'box' => [0.06, 0.0, 0.86, 1.0]],
                ['label' => 'flower', 'box' => [0.31, 0.19, 0.41, 0.26]],
                ['label' => 'blossom', 'box' => [0.21, 0.5, 0.4, 0.22]],
            ],
        ],
        'portrait/10' => [
            'size' => [1500, 2000],
            'subjects' => [
                ['label' => 'flower spike', 'box' => [0.23, 0.07, 0.64, 0.68]],
                ['label' => 'stem', 'box' => [0.54, 0.72, 0.06, 0.28]],
                ['label' => 'flower', 'box' => [0.5, 0.63, 0.16, 0.1]],
                ['label' => 'grass', 'box' => [0.0, 0.72, 1.0, 0.28]],
            ],
        ],
        'portrait/12' => [
            'size' => [1838, 2000],
            'subjects' => [
                ['label' => 'beetle', 'box' => [0.19, 0.04, 0.62, 0.91]],
                ['label' => 'wing cases', 'box' => [0.19, 0.33, 0.62, 0.62]],
                ['label' => 'black spots', 'box' => [0.36, 0.24, 0.29, 0.06]],
                ['label' => 'antenna', 'box' => [0.61, 0.04, 0.08, 0.11]],
            ],
        ],
        'portrait/13' => [
            'size' => [1743, 2000],
            'subjects' => [
                ['label' => 'beetle', 'box' => [0.17, 0.02, 0.65, 0.94]],
                ['label' => 'head', 'box' => [0.41, 0.19, 0.15, 0.1]],
                ['label' => 'abdomen', 'box' => [0.28, 0.69, 0.43, 0.21]],
                ['label' => 'antenna', 'box' => [0.62, 0.02, 0.08, 0.15]],
            ],
        ],
        'portrait/14' => [
            'size' => [1503, 2000],
            'subjects' => [
                ['label' => 'pressed fern', 'box' => [0.1, 0.03, 0.74, 0.92]],
                ['label' => 'roots', 'box' => [0.14, 0.51, 0.59, 0.44]],
                ['label' => 'specimen label', 'box' => [0.09, 0.8, 0.43, 0.12]],
                ['label' => 'color chart', 'box' => [0.91, 0.02, 0.08, 0.53]],
            ],
        ],
        'portrait/15' => [
            'size' => [1500, 2000],
            'subjects' => [
                ['label' => 'snail', 'box' => [0.55, 0.27, 0.1, 0.12]],
                ['label' => 'fern frond', 'box' => [0.41, 0.62, 0.29, 0.28]],
                ['label' => 'leaf', 'box' => [0.3, 0.52, 0.15, 0.1]],
                ['label' => 'rock', 'box' => [0.58, 0.02, 0.35, 0.18]],
            ],
        ],
        'portrait/17' => [
            'size' => [1485, 2000],
            'subjects' => [
                ['label' => 'beetle', 'box' => [0.1, 0.04, 0.8, 0.93]],
                ['label' => 'wing cases', 'box' => [0.16, 0.33, 0.7, 0.62]],
                ['label' => 'thorax', 'box' => [0.22, 0.12, 0.64, 0.23]],
                ['label' => 'head', 'box' => [0.4, 0.04, 0.23, 0.08]],
            ],
        ],
        'portrait/18' => [
            'size' => [1684, 2000],
            'subjects' => [
                ['label' => 'longhorn beetle', 'box' => [0.12, 0.03, 0.78, 0.92]],
                ['label' => 'wing cases', 'box' => [0.38, 0.31, 0.21, 0.39]],
                ['label' => 'antenna', 'box' => [0.12, 0.03, 0.33, 0.14]],
                ['label' => 'leg', 'box' => [0.33, 0.5, 0.06, 0.44]],
            ],
        ],
        'portrait/19' => [
            'size' => [1508, 2000],
            'subjects' => [
                ['label' => 'pressed fern', 'box' => [0.08, 0.02, 0.81, 0.79]],
                ['label' => 'specimen label', 'box' => [0.5, 0.83, 0.43, 0.16]],
                ['label' => 'stamp', 'box' => [0.68, 0.74, 0.13, 0.06]],
                ['label' => 'color chart', 'box' => [0.92, 0.0, 0.08, 0.55]],
            ],
        ],
        'portrait/20' => [
            'size' => [1512, 2000],
            'subjects' => [
                ['label' => 'pressed fern', 'box' => [0.24, 0.17, 0.64, 0.58]],
                ['label' => 'dried frond', 'box' => [0.04, 0.17, 0.27, 0.59]],
                ['label' => 'specimen label', 'box' => [0.56, 0.84, 0.37, 0.16]],
                ['label' => 'envelope', 'box' => [0.41, 0.05, 0.36, 0.12]],
            ],
        ],
        'portrait/22' => [
            'size' => [1245, 1660],
            'subjects' => [
                ['label' => 'click beetle', 'box' => [0.18, 0.02, 0.64, 0.96]],
                ['label' => 'eyespots', 'box' => [0.31, 0.12, 0.3, 0.11]],
                ['label' => 'wing cases', 'box' => [0.27, 0.36, 0.35, 0.62]],
                ['label' => 'antenna', 'box' => [0.51, 0.02, 0.26, 0.18]],
            ],
        ],
        'portrait/23' => [
            'size' => [1492, 2000],
            'subjects' => [
                ['label' => 'beetle', 'box' => [0.15, 0.06, 0.69, 0.89]],
                ['label' => 'wing cases', 'box' => [0.16, 0.37, 0.67, 0.58]],
                ['label' => 'thorax', 'box' => [0.15, 0.16, 0.69, 0.24]],
                ['label' => 'head', 'box' => [0.34, 0.06, 0.31, 0.1]],
            ],
        ],
        'portrait/24' => [
            'size' => [1493, 2000],
            'subjects' => [
                ['label' => 'butterfly', 'box' => [0.13, 0.04, 0.77, 0.41]],
                ['label' => 'butterfly underside', 'box' => [0.17, 0.53, 0.72, 0.4]],
                ['label' => 'specimen label', 'box' => [0.37, 0.39, 0.25, 0.08]],
                ['label' => 'antennae', 'box' => [0.51, 0.06, 0.09, 0.14]],
            ],
        ],
        'portrait/25' => [
            'size' => [1473, 2000],
            'subjects' => [
                ['label' => 'monarch butterfly', 'box' => [0.07, 0.14, 0.85, 0.72]],
                ['label' => 'wing', 'box' => [0.29, 0.38, 0.63, 0.48]],
                ['label' => 'seed pod', 'box' => [0.0, 0.0, 0.45, 1.0]],
                ['label' => 'antennae', 'box' => [0.16, 0.14, 0.25, 0.17]],
            ],
        ],
        'portrait/29' => [
            'size' => [1493, 2000],
            'subjects' => [
                ['label' => 'butterfly', 'box' => [0.16, 0.04, 0.68, 0.39]],
                ['label' => 'butterfly underside', 'box' => [0.18, 0.57, 0.65, 0.36]],
                ['label' => 'specimen label', 'box' => [0.4, 0.42, 0.19, 0.06]],
                ['label' => 'eyespot', 'box' => [0.72, 0.66, 0.06, 0.05]],
            ],
        ],
        'portrait/30' => [
            'size' => [1493, 2000],
            'subjects' => [
                ['label' => 'peacock butterfly', 'box' => [0.14, 0.02, 0.75, 0.39]],
                ['label' => 'butterfly underside', 'box' => [0.16, 0.52, 0.68, 0.39]],
                ['label' => 'specimen label', 'box' => [0.4, 0.4, 0.29, 0.1]],
                ['label' => 'eyespot', 'box' => [0.23, 0.22, 0.13, 0.1]],
            ],
        ],
        'portrait/34' => [
            'size' => [1418, 2000],
            'subjects' => [
                ['label' => 'stag beetle', 'box' => [0.06, 0.24, 0.93, 0.66]],
                ['label' => 'wing cases', 'box' => [0.32, 0.31, 0.45, 0.33]],
                ['label' => 'thorax', 'box' => [0.2, 0.54, 0.34, 0.22]],
                ['label' => 'leg', 'box' => [0.73, 0.41, 0.27, 0.1]],
            ],
        ],
        'portrait/35' => [
            'size' => [1500, 2000],
            'subjects' => [
                ['label' => 'stag beetle', 'box' => [0.11, 0.12, 0.77, 0.78]],
                ['label' => 'mandibles', 'box' => [0.32, 0.12, 0.35, 0.18]],
                ['label' => 'wing cases', 'box' => [0.33, 0.53, 0.34, 0.37]],
                ['label' => 'antenna', 'box' => [0.62, 0.21, 0.26, 0.09]],
            ],
        ],
        'portrait/39' => [
            'size' => [1500, 2000],
            'subjects' => [
                ['label' => 'mounted owl', 'box' => [0.15, 0.05, 0.62, 0.64]],
                ['label' => 'label card', 'box' => [0.26, 0.8, 0.28, 0.18]],
                ['label' => 'driftwood perch', 'box' => [0.2, 0.59, 0.43, 0.3]],
                ['label' => 'wooden base', 'box' => [0.15, 0.76, 0.6, 0.24]],
            ],
        ],
        'portrait/40' => [
            'size' => [1500, 2000],
            'subjects' => [
                ['label' => 'tawny owl', 'box' => [0.5, 0.13, 0.39, 0.82]],
                ['label' => 'dozing owl', 'box' => [0.0, 0.03, 0.53, 0.87]],
                ['label' => 'perch', 'box' => [0.13, 0.82, 0.87, 0.18]],
                ['label' => 'talons', 'box' => [0.53, 0.86, 0.27, 0.09]],
            ],
        ],
    ];
}
