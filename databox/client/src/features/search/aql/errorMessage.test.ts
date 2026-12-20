import {describe, expect, it} from 'vitest';
import {createI18n} from '@/i18n';
import {
    AttributeType,
    type AttributeDefinitionOrBuiltIn,
    type BuiltInAttribute,
} from '@/types/api';
import {getAQLErrorMessage} from './errorMessage';
import {parseAQL} from './parser';
import {validateAST} from './validation';

const definition = (slug: string, type: AttributeType, displayName?: string) =>
    ({
        id: slug,
        slug,
        name: slug,
        displayName,
        type,
    }) as unknown as AttributeDefinitionOrBuiltIn & BuiltInAttribute;

const index = {
    'title': definition('title', AttributeType.Text, 'Titre "principal"'),
    'size': definition('size', AttributeType.FileSize),
    'flag': definition('flag', AttributeType.Boolean),
    'place': definition('place', AttributeType.GeoPoint),
    '@visual': {
        ...definition('@visual', AttributeType.Keyword),
        builtIn: true as const,
    },
};

function message(query: string, lng = 'fr'): string {
    try {
        validateAST(parseAQL(query, true)!, index);
    } catch (e) {
        return getAQLErrorMessage(createI18n(lng).t, e);
    }
    throw new Error(`"${query}" is valid`);
}

describe('getAQLErrorMessage', () => {
    it.each([
        ['', 'La requête est vide'],
        ['title =', 'Fin de requête inattendue'],
        ['title = "a', 'Texte non terminé : le guillemet fermant est absent'],
        [
            'title = @<1:a',
            "Référence d'entité non terminée : le « > » fermant est absent",
        ],
        ['title = @<1>', "Référence d'entité invalide"],
        ['@ = 1', 'Champ intégré invalide'],
        ['title ; 1', 'Caractère inattendu : « ; »'],
        ['title IN "a"', '« ( » attendu'],
        ['title HAS ANY "a"', '« OF » attendu'],
        ['title = "a" "b"', 'Élément inattendu : « b »'],
        ['title = )', 'Élément inattendu : « ) »'],
        ['= 1', 'Nom de champ attendu'],
        ['title NOT "a"', 'BETWEEN ou IN attendu après NOT'],
        ['place WITHIN (1, 2)', 'CIRCLE ou RECTANGLE attendu après WITHIN'],
        [
            'title DOES NOT "a"',
            'CONTAIN, MATCH, START WITH ou END WITH attendu après DOES NOT',
        ],
        ['title "a"', 'Opérateur attendu après « title »'],
    ])('translates the syntax error of %j', (query, expected) => {
        expect(message(query)).toBe(expected);
    });

    it.each([
        ['nope = "a"', "Le champ « nope » n'existe pas"],
        [
            'size = title',
            'Le champ « Titre "principal" » n\'est pas de type « Nombre »',
        ],
        ['title = 12', "La valeur 12 n'est pas de type « Texte »"],
        ['size = true', "La valeur true n'est pas de type « Nombre »"],
        ['flag = 1', "La valeur 1 n'est pas de type « Booléen »"],
        [
            'title > "a"',
            'L\'opérateur « > » ne peut pas être utilisé avec le champ « Titre "principal" » de type « Texte »',
        ],
        [
            'size CONTAINS "a"',
            "L'opérateur « Contient » ne peut pas être utilisé avec le champ « size » de type « Taille de fichier »",
        ],
    ])('translates the validation error of %j', (query, expected) => {
        expect(message(query)).toBe(expected);
    });

    it.each([
        ['@visual = "a" AND title = "b"', '@visual'],
        ['title = "b" OR @visual = "a"', '@visual'],
        ['NOT (@visual = "a" AND title = "b")', '@visual'],
        ['title = "b" AND NOT (@visual = "a")', '@visual'],
        ['@similar = "1" AND title = "b"', '@similar'],
    ])('refuses %j, combined with AND or OR', (query, field) => {
        expect(message(query)).toBe(
            `Le champ « ${field} » ne peut pas être combiné par ET ou OU : ajoutez les autres critères comme des conditions à part`
        );
    });

    it.each(['@visual = "a"', '(@visual = "a")', 'NOT (@visual = "a")'])(
        'accepts %j, alone or inverted',
        query => {
            expect(() =>
                validateAST(parseAQL(query, true)!, index)
            ).not.toThrow();
        }
    );

    it('does not escape the quotes', () => {
        expect(message('nope = "a"', 'en')).toBe('Field "nope" does not exist');
        expect(message('title IN "a"', 'en')).toBe('Expected "("');
    });

    it('gives the message of any other error', () => {
        const {t} = createI18n('fr');

        expect(getAQLErrorMessage(t, new Error('Network Error'))).toBe(
            'Network Error'
        );
        expect(getAQLErrorMessage(t, 'aborted')).toBe('aborted');
    });
});
