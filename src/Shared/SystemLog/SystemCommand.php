<?php

declare(strict_types=1);

namespace App\Shared\SystemLog;

/**
 * Marks a console command whose runs go to the system admins' log: one that changes the system
 * (workspaces, accounts, system admins, the system's settings), as the console's pages do. A
 * command that only reads, or a routine one (a *:gc), is left unmarked.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class SystemCommand
{
}
