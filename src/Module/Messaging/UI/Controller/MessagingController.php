<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Controller;

use App\Module\Messaging\Application\Conversations;
use App\Module\Messaging\Application\MessagingAccess;
use App\Module\Messaging\Application\References;
use App\Module\Messaging\Contract\Dto\Reference;
use App\Module\Messaging\Contract\ReferenceKind;
use App\Module\Messaging\Domain\Exception\ConversationNotFound;
use App\Module\Messaging\Domain\Exception\MessagingRefused;
use App\Module\Messaging\Domain\Model\Conversation;
use App\Module\Messaging\UI\ConversationPage;
use App\Module\Messaging\UI\ReferenceText;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * The messages between members (docs/messages.md). Conversations refuses who may not use them
 * (403) and finds nobody a conversation they are not in (404): each action goes through it first.
 */
#[Route('/messages', name: 'messaging_')]
#[IsGranted('IS_AUTHENTICATED')]
final class MessagingController extends AbstractController
{
    public function __construct(
        private readonly Conversations $conversations,
        private readonly ConversationPage $page,
        private readonly MessagingAccess $access,
        private readonly FormFactoryInterface $forms,
        private readonly TranslatorInterface $translator,
        private readonly MessageTranslator $messages,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('messaging/index.html.twig', ['conversations' => $this->page->list()]);
    }

    /**
     * The count of the top bar's icon, asked every minute as the bell's.
     */
    #[Route('/count', name: 'count', methods: ['GET'])]
    public function count(): JsonResponse
    {
        $response = new JsonResponse(['unread' => $this->conversations->unreadCount()]);
        $response->setPrivate();

        return $response;
    }

    /**
     * The list of the conversations, for an open page told that one of them changed.
     */
    #[Route('/list', name: 'list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $response = $this->render('messaging/_list.stream.html.twig', ['conversations' => $this->page->list(), 'current' => $request->query->getString('current')]);
        $response->headers->set('Content-Type', TurboBundle::STREAM_MEDIA_TYPE);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $form = $this->forms->createNamedBuilder('conversation')
            ->add('to', ChoiceType::class, $this->peopleOptions() + ['label' => 'messaging.new.to'])
            ->add('name', TextType::class, ['label' => 'messaging.new.name', 'help' => 'messaging.new.name_help', 'required' => false, 'attr' => ['maxlength' => Conversations::MAX_NAME]])
            ->add('body', TextareaType::class, ['label' => 'messaging.new.message', 'trim' => false, 'attr' => ['rows' => 5, 'maxlength' => Conversations::MAX_TEXT]])
            ->getForm()->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $id = $this->conversations->start(self::ids($form), self::text($form, 'name'), self::text($form, 'body'));

                return $this->redirectToRoute('messaging_show', ['id' => $id], Response::HTTP_SEE_OTHER);
            } catch (MessagingRefused $e) {
                $this->refuse($form, $e);
            }
        }

        return $this->render('messaging/new.html.twig', ['form' => $form, 'conversations' => $this->page->list()]);
    }

    /**
     * A conversation: its latest messages, or those up to "before", or a page with the message "at".
     */
    #[Route('/{id}', name: 'show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function show(string $id, Request $request): Response
    {
        $conversation = $this->getOr404($id);
        // Turbo fetches a page ahead when its link is hovered: nobody has read it yet.
        if (!str_contains((string) ($request->headers->get('X-Sec-Purpose') ?? $request->headers->get('Sec-Purpose')), 'prefetch')) {
            $this->conversations->read($conversation);
        }

        return $this->conversation($conversation, $this->composer($id, $this->replyTo($conversation, $request)), $this->end($conversation, $request));
    }

    #[Route('/{id}', name: 'send', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function send(string $id, Request $request): Response
    {
        $conversation = $this->getOr404($id);
        $form = $this->composer($id, '')->handleRequest($request);
        $sent = false;
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->conversations->send($id, self::body($form), self::text($form, 'reply_to'));
                $sent = true;
            } catch (MessagingRefused $e) {
                $this->refuse($form, $e);
            }
        }
        // The page says how far it goes: without it (no JavaScript, an older page) it is loaded again.
        if (TurboBundle::STREAM_FORMAT === $request->getPreferredFormat() && $request->request->has('revision')) {
            return $this->changesStream($this->getOr404($id), $request->request->getInt('revision'), $request->request->getInt('position'), $sent ? $this->composer($id, '') : $form);
        }

        return $sent
            ? $this->redirectToRoute('messaging_show', ['id' => $id], Response::HTTP_SEE_OTHER)
            : $this->conversation($conversation, $form, $conversation->lastPosition);
    }

    /**
     * What changed since the page was made, asked by an open one that is looked at: so it is read.
     */
    #[Route('/{id}/changes', name: 'changes', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function changes(string $id, Request $request): Response
    {
        $conversation = $this->getOr404($id);
        $this->conversations->read($conversation);
        $revision = $request->query->getInt('revision');
        if ($revision >= $conversation->revision) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        return $this->changesStream($conversation, $revision, $request->query->getInt('position'));
    }

    /**
     * What the "@" menu offers for what is typed after it; "within" an object, its records.
     */
    #[Route('/{id}/references', name: 'references', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function references(string $id, Request $request, References $references): JsonResponse
    {
        $conversation = $this->getOr404($id);
        $within = $request->query->getString('within');
        $items = [];
        foreach ($references->search($conversation, mb_substr($request->query->getString('query'), 0, 100), '' === $within ? null : $within) as $reference) {
            $items[] = [
                'name' => $reference->name,
                'detail' => $reference->detail ?? $this->translator->trans('messaging.reference.kind.'.$reference->kind->value),
                'text' => ReferenceText::typed($reference),
                'token' => $reference->token(),
            ];
            if (ReferenceKind::Object === $reference->kind) {
                $items[] = $this->recordsOf($reference);
            }
        }
        $response = new JsonResponse(['items' => $items]);
        $response->setPrivate();

        return $response;
    }

    /**
     * Changes a message of one's own: in its place, in a Turbo Frame, or on a page of its own.
     */
    #[Route('/{id}/{message}/edit', name: 'edit', requirements: ['id' => Requirement::UUID, 'message' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function edit(string $id, string $message, Request $request, ReferenceText $references): Response
    {
        try {
            $mine = $this->conversations->mine($id, $message);
            $form = $this->forms->createNamedBuilder('edit_message', data: $references->toEdit($mine->body), options: ['action' => $this->generateUrl('messaging_edit', ['id' => $id, 'message' => $message])])
                ->add('body', TextareaType::class, ['label' => 'messaging.edit.text', 'trim' => false, 'attr' => ['rows' => 4, 'maxlength' => Conversations::MAX_TEXT]])
                ->add('references', HiddenType::class, ['required' => false])
                ->getForm()->handleRequest($request);
            if ($form->isSubmitted() && $form->isValid()) {
                $this->conversations->edit($id, $message, self::body($form));

                return $this->redirectToMessage($id, $mine->position, $message);
            }
        } catch (ConversationNotFound $e) {
            throw $this->createNotFoundException('No such message of yours.', $e);
        } catch (MessagingRefused $e) {
            $this->refuse($form, $e);
        }

        return $this->render('messaging/edit.html.twig', ['id' => $id, 'message' => $mine, 'form' => $form]);
    }

    #[Route('/{id}/{message}/delete', name: 'delete', requirements: ['id' => Requirement::UUID, 'message' => Requirement::UUID], methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function delete(string $id, string $message): Response
    {
        try {
            return $this->redirectToMessage($id, $this->conversations->delete($id, $message)->position, $message);
        } catch (ConversationNotFound $e) {
            throw $this->createNotFoundException('No such message of yours.', $e);
        }
    }

    /**
     * Adds a reaction to a message ("add"), or takes one's own back ("remove").
     */
    #[Route('/{id}/{message}/react', name: 'react', requirements: ['id' => Requirement::UUID, 'message' => Requirement::UUID], methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function react(string $id, string $message, Request $request): Response
    {
        $add = $request->request->getString('add');
        try {
            $position = $this->conversations->react($id, $message, '' === $add ? $request->request->getString('remove') : $add, '' !== $add)->position;
        } catch (ConversationNotFound $e) {
            throw $this->createNotFoundException('No such message.', $e);
        } catch (MessagingRefused $e) {
            $this->addFlash('error', $this->messages->trans($e->reason));

            return $this->redirectToRoute('messaging_show', ['id' => $id], Response::HTTP_SEE_OTHER);
        }
        if (TurboBundle::STREAM_FORMAT !== $request->getPreferredFormat()) {
            return $this->redirectToMessage($id, $position, $message);
        }

        // The message alone: what else changed comes when the page asks.
        return $this->render('messaging/_reacted.stream.html.twig', ['lines' => $this->page->line($this->getOr404($id), $position)], new Response(headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE]));
    }

    /**
     * The members of a group, and what one may do with it.
     */
    #[Route('/{id}/group', name: 'group', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function group(string $id, Request $request): Response
    {
        $conversation = $this->getOr404($id);
        if (!$conversation->isGroup()) {
            throw $this->createNotFoundException('No such group.');
        }
        $people = $this->conversations->people($conversation);
        $manager = $this->conversations->manager($conversation, $people);
        $me = $this->access->me();

        $add = $this->forms->createNamedBuilder('group_add')
            ->add('to', ChoiceType::class, $this->peopleOptions(array_column($people, 'userId')) + ['label' => 'messaging.group.add_label', 'help' => 'messaging.group.add_help'])
            ->getForm()->handleRequest($request);
        $rename = $me !== $manager?->userId ? null : $this->forms->createNamedBuilder('group_rename', data: ['name' => $conversation->name])
            ->add('name', TextType::class, ['label' => 'messaging.group.name', 'attr' => ['maxlength' => Conversations::MAX_NAME]])
            ->getForm()->handleRequest($request);
        foreach ([[$add, fn () => $this->conversations->add($id, self::ids($add))], [$rename, fn () => $this->conversations->rename($id, null === $rename ? '' : self::text($rename, 'name'))]] as [$form, $do]) {
            if (null === $form || !$form->isSubmitted() || !$form->isValid()) {
                continue;
            }
            try {
                $do();
                $this->addFlash('success', $this->translator->trans('messaging.group.saved'));

                return $this->redirectToRoute('messaging_group', ['id' => $id], Response::HTTP_SEE_OTHER);
            } catch (MessagingRefused $e) {
                $this->refuse($form, $e);
            }
        }

        return $this->render('messaging/group.html.twig', [
            'conversation' => $conversation,
            'people' => $people,
            'manager' => $manager,
            'me' => $me,
            'add' => $add,
            'rename' => $rename,
            'conversations' => $this->page->list(),
        ]);
    }

    /**
     * Takes someone out of a group, or oneself.
     */
    #[Route('/{id}/group/{user}/remove', name: 'remove', requirements: ['id' => Requirement::UUID, 'user' => Requirement::UUID], methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_token')]
    public function remove(string $id, string $user): Response
    {
        try {
            if ($user === $this->access->me()) {
                $this->conversations->leave($id);
                $this->addFlash('success', $this->translator->trans('messaging.group.left'));

                return $this->redirectToRoute('messaging_index', [], Response::HTTP_SEE_OTHER);
            }
            $this->conversations->remove($id, $user);
        } catch (ConversationNotFound $e) {
            throw $this->createNotFoundException('No such group of yours.', $e);
        }
        $this->addFlash('success', $this->translator->trans('messaging.group.saved'));

        return $this->redirectToRoute('messaging_group', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    private function getOr404(string $id): Conversation
    {
        try {
            return $this->conversations->get($id);
        } catch (ConversationNotFound $e) {
            throw $this->createNotFoundException('No such conversation of yours.', $e);
        }
    }

    /**
     * @param FormInterface<mixed> $composer
     */
    private function conversation(Conversation $conversation, FormInterface $composer, int $end): Response
    {
        $people = $this->conversations->people($conversation);

        return $this->render('messaging/show.html.twig', [
            'conversation' => $conversation,
            'title' => $this->page->title($conversation, $people),
            'people' => $people,
            'lines' => $this->page->lines($conversation, $end),
            'first' => max(1, $end - ConversationPage::MESSAGES + 1),
            'latest' => $end >= $conversation->lastPosition,
            'composer' => $this->conversations->hasReaders($people) ? $composer : null,
            'reply' => $this->quote($conversation, $composer),
            'conversations' => $this->page->list(),
        ], $composer->isSubmitted() ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null);
    }

    /**
     * What an open page lacks, as Turbo Streams: the messages past its last one added, those changed
     * put in the place of the old.
     *
     * @param FormInterface<mixed>|null $composer null: left as it is, someone may be writing
     */
    private function changesStream(Conversation $conversation, int $revision, int $position, ?FormInterface $composer = null): Response
    {
        $response = $this->render('messaging/_changes.stream.html.twig', [
            'conversation' => $conversation,
            'lines' => $this->page->changes($conversation, $revision),
            'position' => $position,
            'composer' => $composer,
            'reply' => null === $composer ? null : $this->quote($conversation, $composer),
            'conversations' => $this->page->list(),
        ], new Response(status: true === $composer?->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        $response->headers->set('Content-Type', TurboBundle::STREAM_MEDIA_TYPE);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * @return FormInterface<mixed>
     */
    private function composer(string $id, string $replyTo): FormInterface
    {
        return $this->forms->createNamedBuilder('message', data: ['reply_to' => $replyTo], options: ['action' => $this->generateUrl('messaging_send', ['id' => $id])])
            ->add('body', TextareaType::class, ['label' => 'messaging.composer.label', 'trim' => false, 'attr' => ['rows' => 2, 'maxlength' => Conversations::MAX_TEXT, 'placeholder' => 'messaging.composer.placeholder']])
            ->add('reply_to', HiddenType::class, ['required' => false])
            ->add('references', HiddenType::class, ['required' => false])
            ->getForm();
    }

    private function replyTo(Conversation $conversation, Request $request): string
    {
        return $this->conversations->message($conversation, $request->query->getString('reply'))->id ?? '';
    }

    /**
     * The message the composer answers, as its page shows it.
     *
     * @param FormInterface<mixed> $composer
     *
     * @return array{message: mixed, author: mixed, mine: bool, html: string, excerpt: string, reactions: mixed, quote: mixed}|null
     */
    private function quote(Conversation $conversation, FormInterface $composer): ?array
    {
        $message = $this->conversations->message($conversation, self::text($composer, 'reply_to'));

        return null === $message ? null : ($this->page->line($conversation, $message->position)[0] ?? null);
    }

    /**
     * The menu's step from an object to one of its records.
     *
     * @return array{name: string, detail: string, within: string}
     */
    private function recordsOf(Reference $object): array
    {
        return ['name' => $object->name.' ›', 'detail' => $this->translator->trans('messaging.reference.a_record'), 'within' => $object->id];
    }

    /**
     * The position of the page's last message.
     */
    private function end(Conversation $conversation, Request $request): int
    {
        $last = $conversation->lastPosition;
        $before = $request->query->getInt('before');
        if ($before > 1) {
            return min($before - 1, $last);
        }
        $at = $request->query->getInt('at');

        // On the latest page when it is there; else some messages after it, to read it in its place.
        return $at < 1 || $last - $at < ConversationPage::MESSAGES ? $last : $at + 10;
    }

    private function redirectToMessage(string $id, int $position, string $message): Response
    {
        return $this->redirectToRoute('messaging_show', ['id' => $id, 'at' => $position, '_fragment' => 'message-'.$message], Response::HTTP_SEE_OTHER);
    }

    /**
     * @param list<string> $without
     *
     * @return array<string, mixed>
     */
    private function peopleOptions(array $without = []): array
    {
        $others = array_diff_key($this->access->others(), array_flip($without));
        $names = array_count_values(array_map(static fn ($member): string => $member->displayName, $others));

        return [
            'choices' => array_keys($others),
            // The email only where a name is not enough: the members need not know each other's.
            'choice_label' => static fn (string $id): string => $others[$id]->displayName.($names[$others[$id]->displayName] > 1 ? ' ('.$others[$id]->email.')' : ''),
            'choice_translation_domain' => false,
            'multiple' => true,
            'autocomplete' => true,
        ];
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function refuse(FormInterface $form, MessagingRefused $e): void
    {
        $form->addError(new FormError($this->messages->trans($e->reason)));
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private static function text(FormInterface $form, string $field): string
    {
        $value = $form->get($field)->getData();

        return \is_string($value) ? $value : '';
    }

    /**
     * The text to keep: each name the menu wrote gives its place to what it stands for.
     *
     * @param FormInterface<mixed> $form
     */
    private static function body(FormInterface $form): string
    {
        return ReferenceText::toKeep(self::text($form, 'body'), self::text($form, 'references'));
    }

    /**
     * @param FormInterface<mixed> $form
     *
     * @return list<string>
     */
    private static function ids(FormInterface $form): array
    {
        $ids = $form->get('to')->getData();

        return \is_array($ids) ? array_values(array_filter($ids, \is_string(...))) : [];
    }
}
