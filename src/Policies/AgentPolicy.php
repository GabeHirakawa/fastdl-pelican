<?php

namespace GabeHirakawa\Fastdl\Policies;

use App\Policies\DefaultAdminPolicies;

class AgentPolicy
{
    use DefaultAdminPolicies;

    protected string $modelName = 'fastdl_agent';
}
