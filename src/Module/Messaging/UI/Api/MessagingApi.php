<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Api;

use App\Module\Messaging\Application\MessagingAccess;
use App\Module\Messaging\Domain\Exception\ConversationNotFound;
use App\Module\Messaging\Domain\Exception\MessagingRefused;
use App\Shared\Api\ApiProblemException;
use App\Shared\Message\MessageTranslator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What the endpoints of the messages share: the refusals of Conversations as problems, and the
 * members named by a request.
 */
final readonly class MessagingApi
{
    public function __construct(
        private MessagingAccess $access,
        private MessageTranslator $messages,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $do
     *
     * @return T
     */
    public function run(callable $do): mixed
    {
        try {
            return $do();
        } catch (ConversationNotFound $e) {
            throw new NotFoundHttpException('No such conversation or message of yours.', $e);
        } catch (MessagingRefused $e) {
            throw new ApiProblemException($e->tooFast ? Response::HTTP_TOO_MANY_REQUESTS : Response::HTTP_UNPROCESSABLE_ENTITY, $this->messages->trans($e->reason), previous: $e);
        }
    }

    /**
     * The ids, each of a member one may write to: a page offers no other, a request may name any.
     *
     * @param array<mixed> $ids
     *
     * @return list<string>
     */
    public function members(array $ids): array
    {
        $others = $this->access->others();
        $members = [];
        foreach ($ids as $id) {
            if (!\is_string($id) || !isset($others[$id])) {
                throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, \sprintf('"%s" is no member you may write to: GET /api/v1/conversations/members lists them.', \is_scalar($id) ? $id : '?'));
            }
            $members[] = $id;
        }

        return $members;
    }
}
