<?php

declare(strict_types=1);

namespace App\Module\Assistant\Application;

/**
 * The model could not answer: no key, the API refusing the request, unreachable or overloaded.
 * Its message is shown to the member.
 */
final class ModelFailed extends \RuntimeException
{
}
