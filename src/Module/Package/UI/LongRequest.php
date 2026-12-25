<?php

declare(strict_types=1);

namespace App\Module\Package\UI;

use Symfony\Component\HttpFoundation\Request;

/**
 * Runs what may take minutes within a request: a package's trial install, install or upgrade,
 * which writes every record of its seeds.
 *
 * PHP's limits for a page (30 seconds and 128 MB by default) would stop a large package halfway:
 * they are lifted meanwhile, then put back, since in worker mode the process serves other
 * requests next. The session is saved first: PHP locks it until then, and the user's other tabs
 * would wait for the end.
 */
final class LongRequest
{
    private const string MEMORY = '512M';

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public static function run(Request $request, \Closure $work): mixed
    {
        if ($request->hasSession() && $request->getSession()->isStarted()) {
            $request->getSession()->save();
        }
        $time = (int) \ini_get('max_execution_time');
        $memory = (string) \ini_get('memory_limit');
        $raised = '-1' !== $memory && ini_parse_quantity($memory) < ini_parse_quantity(self::MEMORY);
        set_time_limit(0);
        if ($raised) {
            ini_set('memory_limit', self::MEMORY);
        }
        try {
            return $work();
        } finally {
            set_time_limit($time);
            if ($raised) {
                // PHP refuses a limit below what is still in use, with a warning: the higher one stays.
                gc_collect_cycles();
                @ini_set('memory_limit', $memory);
            }
        }
    }
}
