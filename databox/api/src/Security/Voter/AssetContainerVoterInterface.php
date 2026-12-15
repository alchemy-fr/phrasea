<?php

declare(strict_types=1);

namespace App\Security\Voter;

interface AssetContainerVoterInterface
{
    final public const string ASSET_VIEW = 'ASSET_VIEW';
    final public const string ASSET_CREATE = 'ASSET_CREATE';
    final public const string ASSET_EDIT = 'ASSET_EDIT';
    final public const string ASSET_EDIT_ATTRIBUTES = 'ASSET_EDIT_ATTRIBUTES';
    final public const string ASSET_DELETE = 'ASSET_DELETE';
    final public const string ASSET_SHARE = 'ASSET_SHARE';
    final public const string ASSET_OWNER = 'ASSET_OWNER';
    final public const string ASSET_EDIT_PERMISSIONS = 'ASSET_EDIT_PERMISSIONS';
    final public const string ASSET_QUARANTINE = 'ASSET_QUARANTINE';
    final public const string ASSET_QUARANTINE_BYPASS = 'ASSET_QUARANTINE_BYPASS';
    final public const string ASSET_DISCUSSION_READ = 'ASSET_DISCUSSION_READ';
    final public const string ASSET_DISCUSSION_POST = 'ASSET_DISCUSSION_POST';
}
