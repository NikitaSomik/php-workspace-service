<?php

declare(strict_types=1);

use Deptrac\Deptrac\Contract\Config\Collector\DirectoryConfig;
use Deptrac\Deptrac\Contract\Config\DeptracConfig;
use Deptrac\Deptrac\Contract\Config\Layer;
use Deptrac\Deptrac\Contract\Config\Ruleset;

return static function (DeptracConfig $config): void {
    $module = static fn (string $name): Layer => Layer::withName($name)->collectors(DirectoryConfig::create('src/'.$name.'/.*'));
    $contract = static fn (string $name): Layer => Layer::withName($name.'Contract')->collectors(DirectoryConfig::create('src/'.$name.'/Contract/.*'));
    $internals = static fn (string $name): Layer => Layer::withName($name)->collectors(DirectoryConfig::create('src/'.$name.'/(?!Contract/).*'));

    $config
        ->paths('./src')
        ->layers(
            $authContract = $contract('Auth'),
            $auth = $internals('Auth'),
            $workspaceContract = $contract('Workspace'),
            $workspace = $internals('Workspace'),
            $taskContract = $contract('Task'),
            $task = $internals('Task'),
            $auditLog = $module('AuditLog'),
            $notification = $module('Notification'),
            $billing = $module('Billing'),
            $sharedContract = $contract('Shared'),
            $shared = $internals('Shared'),
        )
        ->rulesets(
            Ruleset::forLayer($task)->accesses($taskContract, $authContract, $workspaceContract, $auditLog, $shared, $sharedContract),
            Ruleset::forLayer($taskContract)->accesses($sharedContract),
            Ruleset::forLayer($workspace)->accesses($workspaceContract, $authContract, $auditLog, $shared, $sharedContract),
            Ruleset::forLayer($workspaceContract)->accesses($sharedContract),
            Ruleset::forLayer($auth)->accesses($authContract, $shared, $sharedContract),
            Ruleset::forLayer($authContract)->accesses($sharedContract),
            Ruleset::forLayer($auditLog)->accesses($shared, $sharedContract),
            Ruleset::forLayer($notification)->accesses($taskContract, $workspaceContract, $authContract, $shared, $sharedContract),
            Ruleset::forLayer($billing)->accesses($workspaceContract, $authContract, $shared, $sharedContract),
            Ruleset::forLayer($shared)->accesses($sharedContract),
            Ruleset::forLayer($sharedContract),
        )
    ;
};
