'use client';

import type {ComponentType} from 'react';
import {useTranslation} from 'react-i18next';
import {BugIcon} from 'lucide-react';
import {DropdownMenuItem} from '@alchemy/ui/ui/menu';
import {useModals} from '@alchemy/ui/modals/ModalProvider';
import type {OidcClient} from './oidc';
import {UserDebugDialog} from './UserDebugDialog';

/** The entry of the user menu showing what the tokens of the user say */
export function UserDebugMenuItem({
    client,
    Extra,
}: {
    client: OidcClient;
    /** Section of the application, below the tokens */
    Extra?: ComponentType;
}) {
    const {t} = useTranslation();
    const {openModal} = useModals();

    return (
        <DropdownMenuItem
            data-testid="user-debug"
            onSelect={() =>
                openModal(UserDebugDialog, {client, Extra}, {key: 'user-debug'})
            }
        >
            <BugIcon /> {t('user.debug', 'Debug user')}
        </DropdownMenuItem>
    );
}
