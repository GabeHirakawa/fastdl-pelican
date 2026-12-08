<?php

namespace GabeHirakawa\Fastdl\Policies;

use App\Policies\DefaultAdminPolicies;

/**
 * Admin-area access to shared storage. Storage that owners add for their own servers is
 * handled on the server's FastDL page and never goes through this policy.
 */
class StorageTargetPolicy
{
    use DefaultAdminPolicies;

    protected string $modelName = 'fastdl_storage';
}
