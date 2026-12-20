<?php

declare(strict_types=1);

namespace App\Fixture\ImageSubject\Manifest;

/**
 * Images of the "reportage" theme of the fixtures bucket (news photos of Northbeam Press), keyed by
 * "<orientation>/<variant>": see ImageSubjectCatalog.
 */
final class ReportageImages
{
    public const array IMAGES = [
        'landscape/1' => [
            'size' => [1656, 1242],
            'scene' => [
                'Tennis player trains on an empty court in %s',
                'A tennis player prepares a forehand during a practice session on an empty court in %s.',
                'Un joueur de tennis prépare un coup droit lors d\'une séance d\'entraînement sur un court vide à %s.',
            ],
            'subjects' => [
                ['label' => 'tennis player', 'box' => [0.39, 0.36, 0.18, 0.45]],
                ['label' => 'tennis racket', 'box' => [0.34, 0.34, 0.07, 0.15]],
                ['label' => 'sneakers', 'box' => [0.47, 0.75, 0.1, 0.07]],
                ['label' => 'timing board', 'box' => [0.36, 0.25, 0.1, 0.21]],
                ['label' => 'stadium seats', 'box' => [0.35, 0.0, 0.65, 0.13]],
            ],
        ],
        'landscape/2' => [
            'size' => [2000, 1335],
            'scene' => [
                'Candlelight vigil held in %s',
                'A mourner shelters a candle flame during an evening vigil in %s.',
                'Une personne protège la flamme d\'une bougie lors d\'une veillée, à %s.',
            ],
            'subjects' => [
                ['label' => 'candle', 'box' => [0.68, 0.46, 0.04, 0.19]],
                ['label' => 'hand', 'box' => [0.55, 0.31, 0.25, 0.37]],
                ['label' => 'paper drip guard', 'box' => [0.63, 0.63, 0.17, 0.06]],
                ['label' => 'bokeh lights', 'box' => [0.53, 0.33, 0.12, 0.13]],
                ['label' => 'blurred candle', 'box' => [0.5, 0.77, 0.06, 0.09]],
            ],
        ],
        'landscape/3' => [
            'size' => [2000, 1500],
            'scene' => [
                'Thousands march for climate action in %s',
                'Young protesters carry handmade placards during a climate march in %s.',
                'De jeunes manifestants brandissent des pancartes faites main lors d\'une marche pour le climat à %s.',
            ],
            'subjects' => [
                ['label' => 'banner', 'box' => [0.73, 0.35, 0.21, 0.24]],
                ['label' => 'globe placard', 'box' => [0.13, 0.52, 0.12, 0.23]],
                ['label' => 'cardboard sign', 'box' => [0.13, 0.4, 0.2, 0.15]],
                ['label' => 'handwritten sign', 'box' => [0.46, 0.63, 0.12, 0.12]],
                ['label' => 'street lamp', 'box' => [0.83, 0.17, 0.04, 0.27]],
            ],
        ],
        'landscape/4' => [
            'size' => [2000, 1335],
            'scene' => [
                'Street artist paints a mural in %s',
                'A street artist works on a large spray-painted face on a wall in %s.',
                'Un artiste de rue peint un grand visage à la bombe sur un mur à %s.',
            ],
            'subjects' => [
                ['label' => 'street artist', 'box' => [0.39, 0.29, 0.38, 0.71]],
                ['label' => 'spray can', 'box' => [0.58, 0.34, 0.04, 0.06]],
                ['label' => 'mural', 'box' => [0.4, 0.16, 0.21, 0.44]],
                ['label' => 'tank top', 'box' => [0.5, 0.62, 0.27, 0.38]],
                ['label' => 'tattoo', 'box' => [0.41, 0.51, 0.08, 0.11]],
            ],
        ],
        'landscape/5' => [
            'size' => [2000, 1333],
            'scene' => [
                'Graffiti artist sprays a colourful mural in %s',
                'A graffiti artist wearing a respirator sprays paint on a vivid floral mural in %s.',
                'Un graffeur portant un masque respiratoire peint à la bombe une fresque florale colorée à %s.',
            ],
            'subjects' => [
                ['label' => 'graffiti artist', 'box' => [0.46, 0.0, 0.54, 1.0]],
                ['label' => 'respirator', 'box' => [0.71, 0.18, 0.11, 0.19]],
                ['label' => 'spray can', 'box' => [0.46, 0.6, 0.12, 0.18]],
                ['label' => 'painted flower', 'box' => [0.47, 0.22, 0.29, 0.47]],
                ['label' => 'painted leaf', 'box' => [0.25, 0.61, 0.25, 0.23]],
            ],
        ],
        'landscape/6' => [
            'size' => [2000, 1428],
            'scene' => [
                'Soldier hands water to marathon runners in %s',
                'A uniformed volunteer hands a cup of water to a runner during a marathon in %s.',
                'Une militaire en uniforme tend un gobelet d\'eau à un coureur lors d\'un marathon à %s.',
            ],
            'subjects' => [
                ['label' => 'runner', 'box' => [0.0, 0.05, 0.45, 0.95]],
                ['label' => 'soldier', 'box' => [0.4, 0.1, 0.57, 0.9]],
                ['label' => 'paper cup', 'box' => [0.39, 0.52, 0.06, 0.08]],
                ['label' => 'military cap', 'box' => [0.71, 0.1, 0.18, 0.14]],
                ['label' => 'headband', 'box' => [0.1, 0.09, 0.14, 0.09]],
            ],
        ],
        'landscape/7' => [
            'size' => [2000, 1335],
            'scene' => [
                'Women\'s soccer players battle for the ball in %s',
                'Two players fight for possession of the ball during a women\'s soccer match in %s.',
                'Deux joueuses se disputent le ballon lors d\'un match de football féminin à %s.',
            ],
            'subjects' => [
                ['label' => 'soccer ball', 'box' => [0.33, 0.81, 0.09, 0.14]],
                ['label' => 'player in red', 'box' => [0.2, 0.08, 0.3, 0.85]],
                ['label' => 'player in white', 'box' => [0.49, 0.09, 0.38, 0.85]],
                ['label' => 'referee', 'box' => [0.73, 0.26, 0.11, 0.47]],
                ['label' => 'scoreboard', 'box' => [0.71, 0.23, 0.27, 0.25]],
            ],
        ],
        'landscape/8' => [
            'size' => [2000, 1367],
            'scene' => [
                'Runners take part in a city road race in %s',
                'Runners wearing race bibs make their way along a closed street during a road race in %s.',
                'Des coureurs portant des dossards avancent dans une rue fermée lors d\'une course sur route à %s.',
            ],
            'subjects' => [
                ['label' => 'runner in purple', 'box' => [0.33, 0.06, 0.32, 0.94]],
                ['label' => 'runner in grey', 'box' => [0.12, 0.09, 0.27, 0.91]],
                ['label' => 'race bib', 'box' => [0.43, 0.58, 0.13, 0.13]],
                ['label' => 'sunglasses', 'box' => [0.42, 0.15, 0.08, 0.05]],
                ['label' => 'baseball cap', 'box' => [0.24, 0.09, 0.09, 0.09]],
            ],
        ],
        'landscape/9' => [
            'size' => [2000, 1459],
            'scene' => [
                'Players clash during a league soccer match in %s',
                'Two players jostle for position as the ball runs loose during a league match in %s.',
                'Deux joueurs se bousculent tandis que le ballon roule librement lors d\'un match de championnat à %s.',
            ],
            'subjects' => [
                ['label' => 'soccer ball', 'box' => [0.34, 0.64, 0.07, 0.1]],
                ['label' => 'player in orange', 'box' => [0.61, 0.16, 0.31, 0.67]],
                ['label' => 'player in white', 'box' => [0.48, 0.16, 0.21, 0.61]],
                ['label' => 'referee', 'box' => [0.07, 0.18, 0.08, 0.26]],
                ['label' => 'advertising boards', 'box' => [0.0, 0.26, 0.5, 0.05]],
            ],
        ],
        'landscape/10' => [
            'size' => [2000, 1333],
            'scene' => [
                'Crowd gathers for an evening celebration in %s',
                'Spectators gather beneath a park archway to watch an evening celebration in %s.',
                'Des spectateurs se rassemblent sous une arche dans un parc pour assister à une fête nocturne à %s.',
            ],
            'subjects' => [
                ['label' => 'crowd', 'box' => [0.0, 0.61, 1.0, 0.39]],
                ['label' => 'archway sign', 'box' => [0.28, 0.4, 0.58, 0.15]],
                ['label' => 'yellow scarf', 'box' => [0.45, 0.85, 0.1, 0.11]],
                ['label' => 'smartphone', 'box' => [0.69, 0.6, 0.06, 0.04]],
                ['label' => 'flagpole', 'box' => [0.52, 0.0, 0.02, 0.63]],
            ],
        ],
        'landscape/11' => [
            'size' => [2000, 1235],
            'scene' => [
                'Snowplows clear an airfield runway in %s',
                'Snowplows fitted with rotary brushes clear fresh snow from an airfield runway near %s.',
                'Des chasse-neige équipés de brosses rotatives dégagent la neige fraîche d\'une piste d\'aérodrome près de %s.',
            ],
            'subjects' => [
                ['label' => 'snowplow', 'box' => [0.22, 0.26, 0.56, 0.53]],
                ['label' => 'plow truck', 'box' => [0.78, 0.44, 0.17, 0.25]],
                ['label' => 'cab', 'box' => [0.43, 0.27, 0.15, 0.2]],
                ['label' => 'rotary brush', 'box' => [0.22, 0.56, 0.44, 0.23]],
                ['label' => 'exhaust pipe', 'box' => [0.73, 0.36, 0.03, 0.25]],
            ],
        ],
        'landscape/12' => [
            'size' => [2000, 1500],
            'scene' => [
                'Protesters march against genetically modified food in %s',
                'Demonstrators carry placards and banners against genetically modified food along a city street in %s.',
                'Des manifestants défilent dans une rue avec des pancartes et des banderoles contre les aliments génétiquement modifiés à %s.',
            ],
            'subjects' => [
                ['label' => 'orange placard', 'box' => [0.28, 0.44, 0.11, 0.15]],
                ['label' => 'white banner', 'box' => [0.69, 0.46, 0.16, 0.16]],
                ['label' => 'green banner', 'box' => [0.19, 0.73, 0.66, 0.27]],
                ['label' => 'traffic light placard', 'box' => [0.15, 0.57, 0.07, 0.13]],
                ['label' => 'red cap', 'box' => [0.14, 0.91, 0.08, 0.07]],
            ],
        ],
        'landscape/13' => [
            'size' => [2000, 1500],
            'scene' => [
                'Fans light flares during a soccer match in %s',
                'Supporters set off red flares in the stands while play continues on the pitch during a soccer match in %s.',
                'Des supporters allument des fumigènes rouges dans la tribune pendant que le match de football se poursuit sur la pelouse à %s.',
            ],
            'subjects' => [
                ['label' => 'flares', 'box' => [0.09, 0.37, 0.78, 0.27]],
                ['label' => 'video scoreboard', 'box' => [0.31, 0.14, 0.14, 0.16]],
                ['label' => 'goal', 'box' => [0.44, 0.7, 0.19, 0.1]],
                ['label' => 'soccer players', 'box' => [0.53, 0.77, 0.44, 0.15]],
                ['label' => 'referee', 'box' => [0.81, 0.83, 0.04, 0.09]],
            ],
        ],
        'landscape/14' => [
            'size' => [2000, 1333],
            'scene' => [
                'Firefighters battle a wildfire near %s',
                'Firefighters spray water on flames as a brush fire spreads through woodland near %s.',
                'Des pompiers arrosent les flammes d\'un feu de broussailles qui gagne un bois près de %s.',
            ],
            'subjects' => [
                ['label' => 'fire truck', 'box' => [0.06, 0.47, 0.37, 0.2]],
                ['label' => 'fire crew', 'box' => [0.56, 0.54, 0.17, 0.14]],
                ['label' => 'flames', 'box' => [0.78, 0.35, 0.22, 0.3]],
                ['label' => 'water jet', 'box' => [0.45, 0.52, 0.17, 0.08]],
                ['label' => 'firefighter', 'box' => [0.43, 0.56, 0.03, 0.09]],
            ],
        ],
        'landscape/15' => [
            'size' => [2000, 1303],
            'scene' => [
                'Official speaks to reporters in %s',
                'An official answers journalists\' questions in front of a cluster of microphones in %s.',
                'Un responsable répond aux questions des journalistes devant une forêt de micros à %s.',
            ],
            'subjects' => [
                ['label' => 'man in blue waistcoat', 'box' => [0.29, 0.28, 0.31, 0.72]],
                ['label' => 'microphones', 'box' => [0.53, 0.62, 0.23, 0.22]],
                ['label' => 'red microphone', 'box' => [0.27, 0.71, 0.07, 0.12]],
                ['label' => 'white cap', 'box' => [0.16, 0.15, 0.14, 0.12]],
                ['label' => 'face mask', 'box' => [0.31, 0.35, 0.09, 0.09]],
            ],
        ],
        'landscape/16' => [
            'size' => [2000, 1500],
            'scene' => [
                'Fans pack an outdoor concert in %s',
                'Concertgoers crowd in front of an open-air stage as a cameraman films the band in %s.',
                'Des spectateurs se pressent devant une scène en plein air tandis qu\'un cameraman filme le groupe à %s.',
            ],
            'subjects' => [
                ['label' => 'video camera', 'box' => [0.22, 0.09, 0.12, 0.19]],
                ['label' => 'stage', 'box' => [0.62, 0.27, 0.38, 0.27]],
                ['label' => 'crowd', 'box' => [0.0, 0.33, 1.0, 0.67]],
                ['label' => 'lighting truss', 'box' => [0.47, 0.0, 0.04, 0.4]],
                ['label' => 'tripod', 'box' => [0.0, 0.51, 0.1, 0.29]],
            ],
        ],
        'landscape/17' => [
            'size' => [2000, 1335],
            'scene' => [
                'Players contest a lineout during a rugby match in %s',
                'A player leaps to catch the ball in a lineout during a professional rugby match in %s.',
                'Un joueur s\'élève pour capter le ballon lors d\'une touche pendant un match de rugby professionnel à %s.',
            ],
            'subjects' => [
                ['label' => 'rugby ball', 'box' => [0.49, 0.2, 0.05, 0.08]],
                ['label' => 'player in red', 'box' => [0.42, 0.2, 0.15, 0.51]],
                ['label' => 'player in black', 'box' => [0.3, 0.36, 0.19, 0.5]],
                ['label' => 'supporting player', 'box' => [0.14, 0.73, 0.19, 0.27]],
                ['label' => 'stadium seats', 'box' => [0.0, 0.0, 1.0, 0.19]],
            ],
        ],
        'landscape/18' => [
            'size' => [2000, 1335],
            'scene' => [
                'Cyclists take part in a mass ride in %s',
                'Hundreds of masked cyclists ride along a wide avenue during a bicycle demonstration in %s.',
                'Des centaines de cyclistes masqués roulent sur une large avenue lors d\'une manifestation à vélo à %s.',
            ],
            'subjects' => [
                ['label' => 'cyclist in blue jacket', 'box' => [0.16, 0.59, 0.14, 0.41]],
                ['label' => 'pedestrian', 'box' => [0.77, 0.54, 0.12, 0.45]],
                ['label' => 'police van', 'box' => [0.82, 0.49, 0.09, 0.12]],
                ['label' => 'traffic light', 'box' => [0.25, 0.16, 0.03, 0.1]],
                ['label' => 'bike basket', 'box' => [0.62, 0.7, 0.06, 0.04]],
            ],
        ],
        'landscape/19' => [
            'size' => [1632, 1224],
            'scene' => [
                'Shoppers crowd a night market in %s',
                'Shoppers crowd a narrow night market lit by paper lanterns and neon signs in %s.',
                'Des promeneurs se pressent dans un marché de nuit étroit éclairé par des lanternes en papier et des enseignes lumineuses à %s.',
            ],
            'subjects' => [
                ['label' => 'paper lantern', 'box' => [0.39, 0.06, 0.1, 0.15]],
                ['label' => 'illuminated menu board', 'box' => [0.46, 0.54, 0.12, 0.11]],
                ['label' => 'food stall', 'box' => [0.47, 0.64, 0.18, 0.25]],
                ['label' => 'neon sign', 'box' => [0.85, 0.18, 0.06, 0.17]],
                ['label' => 'pink shop sign', 'box' => [0.12, 0.17, 0.06, 0.2]],
            ],
        ],
        'landscape/20' => [
            'size' => [2000, 1500],
            'scene' => [
                'Ancient mosaic floor exposed at an excavation site in %s',
                'An ancient mosaic floor lies exposed among stone foundations at an archaeological site in %s.',
                'Un sol en mosaïque antique apparaît entre des fondations de pierre sur un site archéologique à %s.',
            ],
            'subjects' => [
                ['label' => 'mosaic floor', 'box' => [0.34, 0.5, 0.47, 0.45]],
                ['label' => 'stone wall', 'box' => [0.22, 0.29, 0.48, 0.12]],
                ['label' => 'stone block', 'box' => [0.68, 0.35, 0.11, 0.05]],
                ['label' => 'railing', 'box' => [0.0, 0.05, 1.0, 0.13]],
                ['label' => 'pedestrian', 'box' => [0.56, 0.03, 0.02, 0.07]],
            ],
        ],
        'landscape/21' => [
            'size' => [2000, 1333],
            'scene' => [
                'Official holds a press briefing in %s',
                'An official speaks from a lectern to reporters seated at long desks during a press briefing in %s.',
                'Un responsable s\'adresse depuis un pupitre aux journalistes installés à de longues tables lors d\'un point presse à %s.',
            ],
            'subjects' => [
                ['label' => 'lectern', 'box' => [0.47, 0.4, 0.12, 0.13]],
                ['label' => 'speaker', 'box' => [0.48, 0.3, 0.08, 0.14]],
                ['label' => 'flag', 'box' => [0.43, 0.27, 0.04, 0.24]],
                ['label' => 'display screen', 'box' => [0.32, 0.29, 0.11, 0.1]],
                ['label' => 'laptop', 'box' => [0.1, 0.67, 0.1, 0.1]],
            ],
        ],
        'landscape/22' => [
            'size' => [2000, 1368],
            'scene' => [
                'Heavy rain floods streets in %s',
                'Motorcyclists ride through floodwater after heavy rain submerged a residential street in %s.',
                'Des motocyclistes traversent l\'eau après de fortes pluies qui ont inondé une rue résidentielle à %s.',
            ],
            'subjects' => [
                ['label' => 'apartment building', 'box' => [0.23, 0.28, 0.27, 0.36]],
                ['label' => 'flooded street', 'box' => [0.06, 0.52, 0.64, 0.3]],
                ['label' => 'motorcyclists', 'box' => [0.23, 0.69, 0.17, 0.11]],
                ['label' => 'utility pole', 'box' => [0.41, 0.64, 0.09, 0.18]],
                ['label' => 'car', 'box' => [0.66, 0.56, 0.04, 0.04]],
            ],
        ],
        'landscape/23' => [
            'size' => [2000, 1333],
            'scene' => [
                'Supporters pack a political rally in %s',
                'A dense crowd of supporters fills a park during an election rally in %s.',
                'Une foule compacte de partisans remplit un parc lors d\'un meeting électoral à %s.',
            ],
            'subjects' => [
                ['label' => 'crowd', 'box' => [0.0, 0.28, 1.0, 0.72]],
                ['label' => 'letter sign', 'box' => [0.68, 0.26, 0.21, 0.09]],
                ['label' => 'child in orange', 'box' => [0.38, 0.53, 0.11, 0.18]],
                ['label' => 'placard', 'box' => [0.62, 0.67, 0.08, 0.08]],
                ['label' => 'red cap', 'box' => [0.75, 0.78, 0.07, 0.04]],
            ],
        ],
        'landscape/24' => [
            'size' => [2000, 1500],
            'scene' => [
                'Brass band parades through the streets of %s',
                'Members of a brass band in black and gold uniforms march along a street during a parade in %s.',
                'Les membres d\'une fanfare en uniforme noir et or défilent dans une rue lors d\'une parade à %s.',
            ],
            'subjects' => [
                ['label' => 'trombonist', 'box' => [0.07, 0.05, 0.33, 0.95]],
                ['label' => 'trombone', 'box' => [0.15, 0.13, 0.43, 0.34]],
                ['label' => 'tuba', 'box' => [0.76, 0.38, 0.14, 0.31]],
                ['label' => 'snare drum', 'box' => [0.02, 0.59, 0.08, 0.11]],
                ['label' => 'spectators', 'box' => [0.33, 0.49, 0.11, 0.31]],
            ],
        ],
        'landscape/25' => [
            'size' => [2000, 1500],
            'scene' => [
                'Supporters attend a campaign rally in %s',
                'Supporters crowd a school gymnasium as speakers address a campaign rally in %s.',
                'Des partisans remplissent un gymnase scolaire pendant que des orateurs prennent la parole lors d\'un meeting de campagne à %s.',
            ],
            'subjects' => [
                ['label' => 'woman in striped top', 'box' => [0.44, 0.33, 0.06, 0.25]],
                ['label' => 'man in dark suit', 'box' => [0.53, 0.3, 0.07, 0.28]],
                ['label' => 'vertical banner', 'box' => [0.3, 0.26, 0.05, 0.25]],
                ['label' => 'flag', 'box' => [0.71, 0.2, 0.11, 0.1]],
                ['label' => 'white cap', 'box' => [0.15, 0.49, 0.15, 0.11]],
            ],
        ],
        'landscape/26' => [
            'size' => [2000, 1333],
            'scene' => [
                'Fans light flares in the stands in %s',
                'Supporters wave flags and light flares behind a fence during a soccer match in %s.',
                'Des supporters agitent des drapeaux et allument des fumigènes derrière une grille lors d\'un match de football à %s.',
            ],
            'subjects' => [
                ['label' => 'flares', 'box' => [0.25, 0.69, 0.55, 0.12]],
                ['label' => 'striped flag', 'box' => [0.08, 0.29, 0.12, 0.21]],
                ['label' => 'green and white flag', 'box' => [0.46, 0.47, 0.17, 0.15]],
                ['label' => 'fence', 'box' => [0.1, 0.8, 0.9, 0.06]],
                ['label' => 'banner', 'box' => [0.18, 0.83, 0.82, 0.17]],
            ],
        ],
        'landscape/27' => [
            'size' => [2000, 1333],
            'scene' => [
                'Striking workers rally on the picket line in %s',
                'Striking workers in red shirts hold up placards on a picket line in %s.',
                'Des grévistes vêtus de rouge brandissent des pancartes sur un piquet de grève à %s.',
            ],
            'subjects' => [
                ['label' => 'man in grey hoodie', 'box' => [0.18, 0.35, 0.32, 0.65]],
                ['label' => 'placard', 'box' => [0.13, 0.01, 0.2, 0.48]],
                ['label' => 'strike sign', 'box' => [0.66, 0.56, 0.17, 0.34]],
                ['label' => 'raised fist', 'box' => [0.53, 0.34, 0.05, 0.06]],
                ['label' => 'wooden stick', 'box' => [0.21, 0.55, 0.03, 0.25]],
            ],
        ],
        'landscape/28' => [
            'size' => [1920, 1280],
            'scene' => [
                'Supporters reach out at a packed indoor rally in %s',
                'Supporters reach out and film with their phones at a packed indoor rally in %s.',
                'Des partisans tendent les bras et filment avec leur téléphone lors d\'un meeting bondé en salle à %s.',
            ],
            'subjects' => [
                ['label' => 'smartphone', 'box' => [0.68, 0.51, 0.05, 0.15]],
                ['label' => 'woman in red', 'box' => [0.47, 0.37, 0.11, 0.23]],
                ['label' => 'camera', 'box' => [0.53, 0.69, 0.18, 0.23]],
                ['label' => 'video camera', 'box' => [0.8, 0.43, 0.16, 0.23]],
                ['label' => 'stage lights', 'box' => [0.7, 0.08, 0.25, 0.19]],
            ],
        ],
        'landscape/31' => [
            'size' => [2000, 1333],
            'scene' => [
                'Helicopter drops water on a forest fire near %s',
                'A helicopter releases a bucket of water over a smoke-filled forest during a wildfire near %s.',
                'Un hélicoptère largue un seau d\'eau au-dessus d\'une forêt enfumée lors d\'un incendie près de %s.',
            ],
            'subjects' => [
                ['label' => 'helicopter', 'box' => [0.45, 0.27, 0.13, 0.08]],
                ['label' => 'water cascade', 'box' => [0.2, 0.39, 0.28, 0.53]],
                ['label' => 'water bucket', 'box' => [0.48, 0.36, 0.02, 0.03]],
                ['label' => 'forest', 'box' => [0.0, 0.75, 1.0, 0.25]],
            ],
        ],
        'landscape/32' => [
            'size' => [1800, 1197],
            'scene' => [
                'Teams pack down for a scrum in a rugby match in %s',
                'Forwards from both teams bind together in a scrum as the ball is put in during a rugby match in %s.',
                'Les avants des deux équipes se lient en mêlée au moment de l\'introduction du ballon lors d\'un match de rugby à %s.',
            ],
            'subjects' => [
                ['label' => 'rugby ball', 'box' => [0.52, 0.58, 0.11, 0.1]],
                ['label' => 'player in yellow', 'box' => [0.18, 0.25, 0.39, 0.7]],
                ['label' => 'man in red shirt', 'box' => [0.51, 0.0, 0.19, 0.24]],
                ['label' => 'rugby boot', 'box' => [0.34, 0.86, 0.13, 0.09]],
                ['label' => 'spectators', 'box' => [0.02, 0.03, 0.48, 0.16]],
            ],
        ],
        'landscape/33' => [
            'size' => [1650, 1100],
            'scene' => [
                'Archaeologists excavate a forest site near %s',
                'Archaeologists dig carefully through the soil with trowels and brushes at an excavation site near %s.',
                'Des archéologues fouillent minutieusement le sol avec des truelles et des pinceaux sur un chantier de fouilles près de %s.',
            ],
            'subjects' => [
                ['label' => 'archaeologist', 'box' => [0.34, 0.19, 0.37, 0.65]],
                ['label' => 'bucket', 'box' => [0.4, 0.57, 0.15, 0.23]],
                ['label' => 'trowel', 'box' => [0.31, 0.37, 0.03, 0.09]],
                ['label' => 'navy cap', 'box' => [0.61, 0.15, 0.19, 0.25]],
                ['label' => 'black tubs', 'box' => [0.06, 0.1, 0.19, 0.11]],
            ],
        ],
        'landscape/36' => [
            'size' => [2000, 1500],
            'scene' => [
                'Cyclists gather for a group ride in %s',
                'Cyclists in high-visibility vests gather on a tree-lined square before a group ride in %s.',
                'Des cyclistes en gilets fluorescents se rassemblent sur une place arborée avant une sortie collective, à %s.',
            ],
            'subjects' => [
                ['label' => 'cyclists', 'box' => [0.29, 0.62, 0.5, 0.18]],
                ['label' => 'trees', 'box' => [0.05, 0.03, 0.9, 0.62]],
                ['label' => 'high-visibility vest', 'box' => [0.455, 0.64, 0.035, 0.06]],
                ['label' => 'street clock', 'box' => [0.12, 0.52, 0.04, 0.1]],
                ['label' => 'building', 'box' => [0.93, 0.0, 0.07, 0.68]],
            ],
        ],
        'landscape/37' => [
            'size' => [2000, 1333],
            'scene' => [
                'Fans cheer at an open-air concert in %s',
                'Concertgoers clap and raise their arms during an open-air night concert in %s.',
                'Des spectateurs applaudissent et lèvent les bras lors d\'un concert de nuit en plein air, à %s.',
            ],
            'subjects' => [
                ['label' => 'clapping woman', 'box' => [0.39, 0.6, 0.22, 0.4]],
                ['label' => 'clapping hands', 'box' => [0.55, 0.61, 0.07, 0.13]],
                ['label' => 'raised arms', 'box' => [0.29, 0.4, 0.15, 0.22]],
                ['label' => 'woman with closed eyes', 'box' => [0.6, 0.73, 0.19, 0.27]],
                ['label' => 'crowd', 'box' => [0.0, 0.4, 1.0, 0.6]],
            ],
        ],
        'landscape/38' => [
            'size' => [2000, 1501],
            'scene' => [
                'Tram runs through city centre in %s',
                'A light-rail tram glides along a tree-lined street in the centre of %s.',
                'Un tramway circule dans une rue arborée du centre-ville, à %s.',
            ],
            'subjects' => [
                ['label' => 'tram', 'box' => [0.14, 0.14, 0.655, 0.78]],
                ['label' => 'destination display', 'box' => [0.22, 0.255, 0.25, 0.065]],
                ['label' => 'headlights', 'box' => [0.255, 0.7, 0.145, 0.055]],
                ['label' => 'pedestrians', 'box' => [0.79, 0.53, 0.11, 0.16]],
                ['label' => 'tree', 'box' => [0.36, 0.0, 0.6, 0.5]],
            ],
        ],
        'landscape/41' => [
            'size' => [2000, 1330],
            'scene' => [
                'Football supporters light flares in %s',
                'Supporters wave flags and light a flare in the stands ahead of a match in %s.',
                'Des supporters agitent des drapeaux et allument un fumigène dans les tribunes avant un match, à %s.',
            ],
            'subjects' => [
                ['label' => 'flare', 'box' => [0.27, 0.28, 0.13, 0.24]],
                ['label' => 'flag', 'box' => [0.54, 0.13, 0.44, 0.87]],
                ['label' => 'red smoke', 'box' => [0.12, 0.0, 0.4, 0.5]],
                ['label' => 'banner', 'box' => [0.0, 0.25, 0.08, 0.55]],
                ['label' => 'raised fist', 'box' => [0.28, 0.71, 0.04, 0.07]],
            ],
        ],
        'landscape/42' => [
            'size' => [2000, 1300],
            'scene' => [
                'Officials hold joint press conference in %s',
                'Two officials stand at lecterns during a joint press conference in %s.',
                'Deux responsables se tiennent derrière des pupitres lors d\'une conférence de presse commune, à %s.',
            ],
            'subjects' => [
                ['label' => 'flag', 'box' => [0.395, 0.0, 0.165, 1.0]],
                ['label' => 'man in dark suit', 'box' => [0.13, 0.31, 0.25, 0.69]],
                ['label' => 'man in grey suit', 'box' => [0.72, 0.21, 0.24, 0.79]],
                ['label' => 'microphone', 'box' => [0.56, 0.53, 0.11, 0.16]],
                ['label' => 'water bottle', 'box' => [0.71, 0.67, 0.04, 0.11]],
            ],
        ],
        'portrait/2' => [
            'size' => [1333, 2000],
            'scene' => [
                'Parade-goer in traditional dress braves the rain in %s',
                'A woman in an embroidered traditional dress and sombrero carries a rainbow umbrella and a flag during a rainy parade in %s.',
                'Une femme en robe traditionnelle brodée et sombrero porte un parapluie arc-en-ciel et un drapeau lors d\'un défilé sous la pluie, à %s.',
            ],
            'subjects' => [
                ['label' => 'woman in folk dress', 'box' => [0.4, 0.37, 0.3, 0.52]],
                ['label' => 'rainbow umbrella', 'box' => [0.41, 0.24, 0.58, 0.14]],
                ['label' => 'sombrero', 'box' => [0.43, 0.37, 0.27, 0.09]],
                ['label' => 'flag', 'box' => [0.73, 0.4, 0.17, 0.16]],
                ['label' => 'protest sign', 'box' => [0.87, 0.45, 0.13, 0.13]],
            ],
        ],
        'portrait/3' => [
            'size' => [1334, 2000],
            'scene' => [
                'Official addresses press briefing in %s',
                'An official speaks at a lectern in front of flags during a press briefing in %s.',
                'Une responsable s\'exprime derrière un pupitre, devant des drapeaux, lors d\'un point presse, à %s.',
            ],
            'subjects' => [
                ['label' => 'speaking woman', 'box' => [0.12, 0.13, 0.69, 0.5]],
                ['label' => 'lectern', 'box' => [0.0, 0.5, 0.81, 0.5]],
                ['label' => 'emblem', 'box' => [0.15, 0.69, 0.36, 0.24]],
                ['label' => 'microphones', 'box' => [0.12, 0.3, 0.34, 0.2]],
                ['label' => 'flag', 'box' => [0.06, 0.0, 0.39, 0.5]],
            ],
        ],
        'portrait/4' => [
            'size' => [1500, 2000],
            'scene' => [
                'Brass band parades through the streets of %s',
                'Members of a brass band in black uniforms play as they march past a pub in %s.',
                'Des membres d\'une fanfare en tenue noire jouent en défilant devant un pub, à %s.',
            ],
            'subjects' => [
                ['label' => 'trumpeter', 'box' => [0.15, 0.32, 0.4, 0.67]],
                ['label' => 'trumpet', 'box' => [0.32, 0.4, 0.2, 0.1]],
                ['label' => 'brass horn', 'box' => [0.57, 0.32, 0.12, 0.16]],
                ['label' => 'sheet music', 'box' => [0.41, 0.385, 0.11, 0.06]],
                ['label' => 'pub sign', 'box' => [0.73, 0.11, 0.14, 0.15]],
            ],
        ],
        'portrait/5' => [
            'size' => [1329, 2000],
            'scene' => [
                'Residents wade through flooded street in %s',
                'Residents wade through a flooded street beside a wall marked with water-level gauges in %s.',
                'Des habitants marchent dans une rue inondée, le long d\'un mur gradué indiquant le niveau de l\'eau, à %s.',
            ],
            'subjects' => [
                ['label' => 'floodwater', 'box' => [0.0, 0.42, 0.83, 0.58]],
                ['label' => 'man in white t-shirt', 'box' => [0.53, 0.37, 0.08, 0.215]],
                ['label' => 'woman with bag', 'box' => [0.355, 0.41, 0.125, 0.18]],
                ['label' => 'flood gauge', 'box' => [0.6, 0.29, 0.2, 0.28]],
                ['label' => 'parking sign', 'box' => [0.225, 0.215, 0.06, 0.075]],
            ],
        ],
        'portrait/7' => [
            'size' => [1358, 2000],
            'scene' => [
                'Guitarist performs on stage in %s',
                'A guitarist in red-tinted sunglasses performs on stage during a concert in %s.',
                'Un guitariste aux lunettes teintées de rouge se produit sur scène lors d\'un concert, à %s.',
            ],
            'subjects' => [
                ['label' => 'guitarist', 'box' => [0.34, 0.26, 0.51, 0.74]],
                ['label' => 'electric guitar', 'box' => [0.13, 0.43, 0.43, 0.27]],
                ['label' => 'microphone', 'box' => [0.31, 0.39, 0.15, 0.07]],
                ['label' => 'sunglasses', 'box' => [0.56, 0.325, 0.09, 0.035]],
                ['label' => 'audience', 'box' => [0.0, 0.72, 0.44, 0.28]],
            ],
        ],
        'portrait/8' => [
            'size' => [1600, 2000],
            'scene' => [
                'Military photographer smiles behind her camera in %s',
                'A smiling service member in camouflage uniform holds a digital camera during an outdoor event in %s.',
                'Une militaire souriante en treillis tient un appareil photo numérique lors d\'un événement en plein air, à %s.',
            ],
            'subjects' => [
                ['label' => 'camera', 'box' => [0.475, 0.565, 0.47, 0.325]],
                ['label' => 'face', 'box' => [0.245, 0.12, 0.4, 0.43]],
                ['label' => 'hands', 'box' => [0.42, 0.6, 0.29, 0.4]],
                ['label' => 'camouflage uniform', 'box' => [0.0, 0.47, 1.0, 0.53]],
                ['label' => 'camera lens', 'box' => [0.7, 0.68, 0.245, 0.21]],
            ],
        ],
        'portrait/9' => [
            'size' => [1333, 2000],
            'scene' => [
                'Runners compete in city marathon in %s',
                'Runners wearing race bibs make their way along a road during a marathon in %s.',
                'Des coureurs portant des dossards avancent sur une route lors d\'un marathon, à %s.',
            ],
            'subjects' => [
                ['label' => 'runner in black t-shirt', 'box' => [0.5, 0.25, 0.29, 0.58]],
                ['label' => 'runner in navy cap', 'box' => [0.04, 0.27, 0.26, 0.53]],
                ['label' => 'race bib', 'box' => [0.6, 0.44, 0.1, 0.065]],
                ['label' => 'traffic cone', 'box' => [0.26, 0.465, 0.09, 0.15]],
                ['label' => 'road sign', 'box' => [0.66, 0.22, 0.14, 0.115]],
            ],
        ],
        'portrait/10' => [
            'size' => [1500, 2000],
            'scene' => [
                'Trumpet player poses for a portrait in %s',
                'A trumpet player poses with his instrument for a studio portrait in %s.',
                'Un trompettiste pose avec son instrument pour un portrait en studio, à %s.',
            ],
            'subjects' => [
                ['label' => 'face', 'box' => [0.18, 0.17, 0.43, 0.38]],
                ['label' => 'trumpet', 'box' => [0.125, 0.4, 0.475, 0.6]],
                ['label' => 'hands', 'box' => [0.17, 0.62, 0.36, 0.31]],
                ['label' => 'mouthpiece', 'box' => [0.125, 0.4, 0.07, 0.09]],
                ['label' => 'black sweater', 'box' => [0.0, 0.48, 1.0, 0.52]],
            ],
        ],
        'portrait/12' => [
            'size' => [1429, 2000],
            'scene' => [
                'Amateur rugby players fight for the ball in %s',
                'Players scramble for the ball during a ruck in an amateur rugby match in %s.',
                'Des joueurs se disputent le ballon lors d\'un regroupement pendant un match de rugby amateur, à %s.',
            ],
            'subjects' => [
                ['label' => 'rugby ball', 'box' => [0.64, 0.635, 0.165, 0.07]],
                ['label' => 'tackling player', 'box' => [0.42, 0.4, 0.49, 0.39]],
                ['label' => 'player on the ground', 'box' => [0.16, 0.56, 0.49, 0.24]],
                ['label' => 'player in red jersey', 'box' => [0.67, 0.15, 0.33, 0.63]],
                ['label' => 'standing player', 'box' => [0.01, 0.045, 0.54, 0.68]],
            ],
        ],
        'portrait/13' => [
            'size' => [1232, 1979],
            'scene' => [
                'Footballers clash during league match in %s',
                'A player in an orange kit fights off an opponent\'s challenge during a league match in %s.',
                'Un joueur en maillot orange résiste à la charge d\'un adversaire lors d\'un match de championnat, à %s.',
            ],
            'subjects' => [
                ['label' => 'footballer in orange kit', 'box' => [0.05, 0.03, 0.9, 0.94]],
                ['label' => 'opponent in white kit', 'box' => [0.0, 0.12, 0.24, 0.77]],
                ['label' => 'tattooed arm', 'box' => [0.51, 0.055, 0.44, 0.155]],
                ['label' => 'football boot', 'box' => [0.29, 0.9, 0.21, 0.075]],
                ['label' => 'player in background', 'box' => [0.835, 0.1, 0.145, 0.29]],
            ],
        ],
        'portrait/14' => [
            'size' => [1500, 2000],
            'scene' => [
                'Government building under grey winter skies in %s',
                'A flag flies above a Gothic Revival government building on a grey winter day in %s.',
                'Un drapeau flotte au-dessus d\'un bâtiment gouvernemental de style néogothique par une journée d\'hiver grise, à %s.',
            ],
            'subjects' => [
                ['label' => 'gothic building', 'box' => [0.0, 0.23, 1.0, 0.61]],
                ['label' => 'entrance porch', 'box' => [0.36, 0.71, 0.18, 0.13]],
                ['label' => 'flag', 'box' => [0.48, 0.27, 0.05, 0.09]],
                ['label' => 'tower', 'box' => [0.06, 0.4, 0.15, 0.42]],
                ['label' => 'orange bollard', 'box' => [0.42, 0.81, 0.03, 0.085]],
            ],
        ],
        'portrait/15' => [
            'size' => [1500, 2000],
            'scene' => [
                'Fans file into the stadium before the game in %s',
                'Football fans in team colours stream through the gates of a stadium before a game in %s.',
                'Des supporters aux couleurs de leur équipe franchissent les grilles d\'un stade avant un match, à %s.',
            ],
            'subjects' => [
                ['label' => 'iron gate', 'box' => [0.0, 0.31, 0.9, 0.19]],
                ['label' => 'fans', 'box' => [0.0, 0.0, 0.75, 0.4]],
                ['label' => 'man in red t-shirt', 'box' => [0.51, 0.5, 0.12, 0.17]],
                ['label' => 'straw hat', 'box' => [0.24, 0.705, 0.08, 0.05]],
                ['label' => 'metal barrier', 'box' => [0.665, 0.51, 0.095, 0.11]],
            ],
        ],
        'portrait/17' => [
            'size' => [1500, 2000],
            'scene' => [
                'Player serves during grass-court tennis match in %s',
                'A tennis player tosses the ball to serve during a grass-court match in %s.',
                'Une joueuse de tennis lance la balle pour servir lors d\'un match sur gazon, à %s.',
            ],
            'subjects' => [
                ['label' => 'tennis player', 'box' => [0.19, 0.2, 0.32, 0.585]],
                ['label' => 'tennis racket', 'box' => [0.135, 0.41, 0.07, 0.09]],
                ['label' => 'tennis ball', 'box' => [0.24, 0.125, 0.04, 0.03]],
                ['label' => 'scoreboard', 'box' => [0.0, 0.1, 0.24, 0.3]],
                ['label' => 'spectators', 'box' => [0.65, 0.21, 0.35, 0.21]],
            ],
        ],
        'portrait/18' => [
            'size' => [1333, 2000],
            'scene' => [
                'Wildland firefighters cut a fire line near %s',
                'A crew of wildland firefighters in hard hats cuts a fire line across a steep, rocky hillside near %s.',
                'Une équipe de pompiers forestiers casqués trace une ligne coupe-feu sur une pente rocheuse et escarpée, près de %s.',
            ],
            'subjects' => [
                ['label' => 'firefighters', 'box' => [0.12, 0.04, 0.71, 0.93]],
                ['label' => 'pickaxe', 'box' => [0.66, 0.43, 0.17, 0.06]],
                ['label' => 'red helmet', 'box' => [0.54, 0.655, 0.06, 0.045]],
                ['label' => 'backpack', 'box' => [0.44, 0.49, 0.15, 0.09]],
                ['label' => 'boulder', 'box' => [0.6, 0.15, 0.2, 0.15]],
            ],
        ],
        'portrait/19' => [
            'size' => [1500, 2000],
            'scene' => [
                'Rugby players contest a lineout in %s',
                'A player is lifted to catch the ball at a lineout during a professional rugby match in %s.',
                'Un joueur est soulevé pour capter le ballon lors d\'une touche pendant un match de rugby professionnel, à %s.',
            ],
            'subjects' => [
                ['label' => 'jumping player', 'box' => [0.41, 0.41, 0.09, 0.12]],
                ['label' => 'rugby ball', 'box' => [0.35, 0.325, 0.035, 0.03]],
                ['label' => 'player in red jersey', 'box' => [0.09, 0.545, 0.135, 0.205]],
                ['label' => 'referee', 'box' => [0.89, 0.5, 0.06, 0.1]],
                ['label' => 'floodlights', 'box' => [0.0, 0.2, 1.0, 0.08]],
            ],
        ],
        'portrait/20' => [
            'size' => [1500, 2000],
            'scene' => [
                'Demonstrators march through downtown %s',
                'Demonstrators carrying a flag and placards march through the city centre of %s.',
                'Des manifestants portant un drapeau et des pancartes défilent dans le centre-ville de %s.',
            ],
            'subjects' => [
                ['label' => 'flag', 'box' => [0.34, 0.21, 0.2, 0.375]],
                ['label' => 'woman with backpack', 'box' => [0.4, 0.545, 0.28, 0.455]],
                ['label' => 'patterned backpack', 'box' => [0.455, 0.63, 0.165, 0.21]],
                ['label' => 'protest sign', 'box' => [0.485, 0.465, 0.185, 0.105]],
                ['label' => 'high-rise building', 'box' => [0.0, 0.15, 0.73, 0.4]],
            ],
        ],
        'portrait/22' => [
            'size' => [1500, 2000],
            'scene' => [
                'Wildland firefighter hoses down brush near %s',
                'A wildland firefighter sprays water from a hose on dry ground during mop-up operations near %s.',
                'Un pompier forestier arrose le sol avec une lance lors d\'opérations de noyage, près de %s.',
            ],
            'subjects' => [
                ['label' => 'firefighter', 'box' => [0.1, 0.11, 0.435, 0.76]],
                ['label' => 'water jet', 'box' => [0.53, 0.3, 0.47, 0.3]],
                ['label' => 'fire hose', 'box' => [0.0, 0.22, 0.36, 0.08]],
                ['label' => 'helmet', 'box' => [0.39, 0.11, 0.14, 0.08]],
                ['label' => 'backpack', 'box' => [0.1, 0.35, 0.27, 0.23]],
            ],
        ],
        'portrait/23' => [
            'size' => [1500, 2000],
            'scene' => [
                'Wildfire burns along a forest road near %s',
                'Flames spread through woodland beside a road as a fire service vehicle stands by near %s.',
                'Des flammes progressent dans un bois en bord de route, sous la surveillance d\'un véhicule des pompiers, près de %s.',
            ],
            'subjects' => [
                ['label' => 'forest fire', 'box' => [0.19, 0.2, 0.74, 0.27]],
                ['label' => 'fire service truck', 'box' => [0.36, 0.23, 0.64, 0.77]],
                ['label' => 'side mirror', 'box' => [0.36, 0.4, 0.18, 0.175]],
                ['label' => 'door emblem', 'box' => [0.725, 0.65, 0.15, 0.225]],
                ['label' => 'distant fire engine', 'box' => [0.04, 0.435, 0.045, 0.03]],
            ],
        ],
        'portrait/24' => [
            'size' => [1333, 2000],
            'scene' => [
                'Official addresses annual conference in %s',
                'An official delivers a speech from a lectern at an annual conference in %s.',
                'Une responsable prononce un discours derrière un pupitre lors d\'une conférence annuelle, à %s.',
            ],
            'subjects' => [
                ['label' => 'speaking woman', 'box' => [0.18, 0.11, 0.495, 0.3]],
                ['label' => 'lectern', 'box' => [0.06, 0.405, 0.825, 0.595]],
                ['label' => 'emblem', 'box' => [0.125, 0.52, 0.665, 0.34]],
                ['label' => 'flag', 'box' => [0.7, 0.0, 0.3, 0.98]],
                ['label' => 'microphone', 'box' => [0.355, 0.275, 0.105, 0.135]],
            ],
        ],
        'portrait/25' => [
            'size' => [1328, 2000],
            'scene' => [
                'Military band trumpeter performs in %s',
                'A trumpeter from a navy band plays a solo during an evening concert in %s.',
                'Un trompettiste d\'une fanfare de la marine joue un solo lors d\'un concert du soir, à %s.',
            ],
            'subjects' => [
                ['label' => 'trumpet', 'box' => [0.19, 0.315, 0.4, 0.175]],
                ['label' => 'trumpeter', 'box' => [0.345, 0.14, 0.605, 0.86]],
                ['label' => 'microphone', 'box' => [0.06, 0.24, 0.12, 0.2]],
                ['label' => 'medal ribbons', 'box' => [0.62, 0.41, 0.165, 0.035]],
                ['label' => 'rank insignia', 'box' => [0.75, 0.48, 0.125, 0.1]],
            ],
        ],
        'portrait/29' => [
            'size' => [1569, 2000],
            'scene' => [
                'Football fans in body paint march to the stadium in %s',
                'Supporters in body paint and team colours blow vuvuzelas as they march to a football match in %s.',
                'Des supporters peints aux couleurs de leur équipe soufflent dans des vuvuzelas en marchant vers un match de football, à %s.',
            ],
            'subjects' => [
                ['label' => 'vuvuzela', 'box' => [0.44, 0.39, 0.255, 0.165]],
                ['label' => 'body-painted fan', 'box' => [0.71, 0.255, 0.285, 0.685]],
                ['label' => 'woman in yellow wig', 'box' => [0.24, 0.4, 0.27, 0.46]],
                ['label' => 'flag', 'box' => [0.42, 0.0, 0.245, 0.25]],
                ['label' => 'grass skirt', 'box' => [0.75, 0.6, 0.21, 0.16]],
            ],
        ],
        'portrait/30' => [
            'size' => [1333, 2000],
            'scene' => [
                'Guests pose on the red carpet at a film festival in %s',
                'Guests pose on the red carpet in front of a sponsor wall at a film festival screening in %s.',
                'Des invités posent sur le tapis rouge devant un mur de partenaires lors de la projection d\'un festival de cinéma, à %s.',
            ],
            'subjects' => [
                ['label' => 'man in pink suit', 'box' => [0.555, 0.135, 0.295, 0.71]],
                ['label' => 'woman in sequined gown', 'box' => [0.35, 0.21, 0.23, 0.605]],
                ['label' => 'woman in white dress', 'box' => [0.125, 0.22, 0.285, 0.605]],
                ['label' => 'blue shawl', 'box' => [0.125, 0.33, 0.265, 0.34]],
                ['label' => 'white sneakers', 'box' => [0.6, 0.72, 0.225, 0.125]],
            ],
        ],
        'portrait/34' => [
            'size' => [1500, 2000],
            'scene' => [
                'Crowds stroll through a night market in %s',
                'Visitors crowd a street lined with neon signs at a night market in %s.',
                'Des visiteurs se pressent dans une rue bordée d\'enseignes lumineuses lors d\'un marché de nuit, à %s.',
            ],
            'subjects' => [
                ['label' => 'crowd', 'box' => [0.0, 0.645, 0.88, 0.325]],
                ['label' => 'neon sign', 'box' => [0.85, 0.33, 0.06, 0.18]],
                ['label' => 'man in grey shirt', 'box' => [0.54, 0.65, 0.175, 0.315]],
                ['label' => 'shopping trolley', 'box' => [0.44, 0.77, 0.115, 0.11]],
                ['label' => 'plastic stools', 'box' => [0.85, 0.78, 0.13, 0.09]],
            ],
        ],
        'portrait/35' => [
            'size' => [1325, 2000],
            'scene' => [
                'Army photographer poses at a military base near %s',
                'A smiling soldier in camouflage uniform poses with a camera outside barracks near %s.',
                'Un soldat souriant en treillis pose avec un appareil photo devant des baraquements, près de %s.',
            ],
            'subjects' => [
                ['label' => 'camera', 'box' => [0.505, 0.725, 0.295, 0.22]],
                ['label' => 'smiling soldier', 'box' => [0.0, 0.09, 0.8, 0.91]],
                ['label' => 'patrol cap', 'box' => [0.335, 0.09, 0.33, 0.13]],
                ['label' => 'flag patch', 'box' => [0.08, 0.47, 0.12, 0.085]],
                ['label' => 'unit sign', 'box' => [0.06, 0.15, 0.29, 0.045]],
            ],
        ],
        'portrait/39' => [
            'size' => [1549, 2000],
            'scene' => [
                'Leading runners battle it out in a road race in %s',
                'Three leading runners stride side by side during a road race through the streets of %s.',
                'Trois coureurs de tête courent côte à côte lors d\'une course sur route dans les rues de %s.',
            ],
            'subjects' => [
                ['label' => 'runner in blue vest', 'box' => [0.57, 0.225, 0.255, 0.565]],
                ['label' => 'runner in sunglasses', 'box' => [0.435, 0.25, 0.145, 0.55]],
                ['label' => 'runner in striped vest', 'box' => [0.265, 0.21, 0.215, 0.6]],
                ['label' => 'race bib', 'box' => [0.35, 0.38, 0.075, 0.06]],
                ['label' => 'running shoes', 'box' => [0.46, 0.7, 0.075, 0.1]],
            ],
        ],
        'portrait/40' => [
            'size' => [1325, 2000],
            'scene' => [
                'Singer performs at a rock concert in %s',
                'A tattooed singer belts out a song in front of the crowd during a rock concert in %s.',
                'Un chanteur tatoué interprète une chanson face au public lors d\'un concert de rock, à %s.',
            ],
            'subjects' => [
                ['label' => 'singer', 'box' => [0.325, 0.135, 0.675, 0.865]],
                ['label' => 'microphone', 'box' => [0.3, 0.295, 0.305, 0.145]],
                ['label' => 'tattooed forearm', 'box' => [0.345, 0.43, 0.155, 0.21]],
                ['label' => 'waistcoat', 'box' => [0.6, 0.37, 0.4, 0.63]],
                ['label' => 'audience', 'box' => [0.075, 0.82, 0.515, 0.18]],
            ],
        ],
    ];
}
