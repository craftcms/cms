<?php

declare(strict_types=1);

namespace CraftCms\Cms\Workflow\UserReview;

use CraftCms\Cms\Support\Facades\Notifications;
use CraftCms\Cms\User\Contracts\CraftUser;
use CraftCms\Cms\User\Elements\User;
use CraftCms\Cms\Workflow\Data\WorkflowStageContext;
use CraftCms\Cms\Workflow\Data\WorkflowStageData;
use CraftCms\Cms\Workflow\Enums\WorkflowStatus;
use CraftCms\Cms\Workflow\Enums\WorkflowTransition;
use CraftCms\Cms\Workflow\Events\WorkflowCommented;
use CraftCms\Cms\Workflow\Events\WorkflowTransitioned;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Uri;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class SendUserReviewNotifications
{
    public function handleTransition(WorkflowTransitioned $event): void
    {
        $run = $event->run->loadMissing('activityRootEvent', 'author');
        $stage = $run->stages()->get($run->currentStage);

        match ($event->transition) {
            WorkflowTransition::Approve => $run->status === WorkflowStatus::Approved
                ? $this->sendApproved($event, $stage)
                : $this->sendReviewRequested($event, $stage),
            WorkflowTransition::Submit, WorkflowTransition::StageApproved, WorkflowTransition::RequestReview => $this->sendReviewRequested($event, $stage),
            WorkflowTransition::Reject => $this->sendChangesRequested($event, $stage),
            WorkflowTransition::Invalidate => $this->sendInvalidated($event, $stage),
            default => null,
        };
    }

    public function handleComment(WorkflowCommented $event): void
    {
        $event->run->loadMissing('activityRootEvent', 'author');
        $this->sendCommented($event);
    }

    private function sendApproved(WorkflowTransitioned $event, ?WorkflowStageData $stage): void
    {
        $recipients = User::find()
            ->status(User::STATUS_ACTIVE)
            ->collect()
            ->filter(fn (User $user): bool => Gate::forUser($user)->allows('saveCanonical', $event->draft));
        $recipients->push($event->run->author->asElement());

        $this->send(
            $event,
            $stage,
            $recipients,
            ApprovedNotificationType::class,
            t('Draft approved'),
            t('“{entry}” completed its approval workflow.', ['entry' => $event->draft->getUiLabel()]),
        );
    }

    private function sendChangesRequested(WorkflowTransitioned $event, ?WorkflowStageData $stage): void
    {
        $this->send(
            $event,
            $stage,
            collect([$event->run->author]),
            ChangesRequestedNotificationType::class,
            t('Changes requested'),
            t('{user} requested changes to “{entry}”.', ['user' => $this->actorName($event), 'entry' => $event->draft->getUiLabel()]),
        );
    }

    private function sendReviewRequested(WorkflowTransitioned $event, ?WorkflowStageData $stage): void
    {
        $context = $this->stageContext($event, $stage);
        $component = $stage?->component();

        if (! $event->run->isPending() || ! $component instanceof UserReviewStage || $context === null) {
            return;
        }

        $this->send(
            $event,
            $stage,
            $component->outstandingReviewers($context),
            ReviewRequestedNotificationType::class,
            t('Review requested'),
            t('“{entry}” is awaiting your approval in {stage}.', [
                'entry' => $event->draft->getUiLabel(),
                'stage' => t($stage->name),
            ]),
        );
    }

    private function sendCommented(WorkflowCommented $event): void
    {
        $recipients = $event->actor->getCraftUserId() === $event->run->authorId
            ? $this->outstandingReviewers($event)
            : collect([$event->run->author]);

        $this->send(
            $event,
            $event->stage,
            $recipients,
            ReviewCommentedNotificationType::class,
            t('New review comment'),
            t('{user} commented on the review for “{entry}”.', ['user' => $this->actorName($event), 'entry' => $event->draft->getUiLabel()]),
        );
    }

    private function sendInvalidated(WorkflowTransitioned $event, ?WorkflowStageData $stage): void
    {
        $this->send(
            $event,
            $stage,
            collect([$event->run->author]),
            InvalidatedNotificationType::class,
            t('Approval reset'),
            t('The review for “{entry}” was reset because its workflow changed.', ['entry' => $event->draft->getUiLabel()]),
        );
    }

    private function actorName(WorkflowTransitioned|WorkflowCommented $event): string
    {
        return $event->actor?->asElement()->getName() ?? t('Someone');
    }

    /** @return Collection<int, User> */
    private function outstandingReviewers(WorkflowCommented $event): Collection
    {
        $context = $this->stageContext($event, $event->stage);
        $component = $event->stage->component();

        if (! $component instanceof UserReviewStage || $context === null) {
            return collect();
        }

        return $component->outstandingReviewers($context);
    }

    private function stageContext(WorkflowTransitioned|WorkflowCommented $event, ?WorkflowStageData $stage): ?WorkflowStageContext
    {
        return $stage === null ? null : new WorkflowStageContext(
            $event->draft,
            $event->run,
            $stage,
            $event->run->payload[$stage->uid] ?? [],
        );
    }

    /**
     * @param  Collection<int, mixed>  $recipients
     * @param  class-string<UserReviewNotificationType>  $type
     */
    private function send(WorkflowTransitioned|WorkflowCommented $event, ?WorkflowStageData $stage, Collection $recipients, string $type, string $title, string $message): void
    {
        $recipients = $recipients
            ->filter(fn ($user): bool => $user instanceof CraftUser && $user->getCraftUserId() !== $event->actor?->getCraftUserId())
            ->unique(fn (CraftUser $user): ?int => $user->getCraftUserId())
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        Notifications::send(new UserReviewNotification(
            type: $type,
            title: $title,
            message: $message,
            workflowName: (string) $event->run->activityRootEvent->data['workflow']['name'],
            entryTitle: $event->draft->getUiLabel(),
            entryUrl: Uri::of($event->draft->getCpEditUrl())->withFragment('workflow')->value(),
            stageName: $stage === null ? null : t($stage->name),
            note: $event->note,
            userName: $event->actor === null ? null : $this->actorName($event),
        ), $recipients);
    }
}
