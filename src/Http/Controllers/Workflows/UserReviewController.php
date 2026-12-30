<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Workflows;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementEditorActions;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Http\Requests\ActivityCommentRequest;
use CraftCms\Cms\Http\Requests\ElementRequest;
use CraftCms\Cms\Http\ViewModels\EntryEditViewModel;
use CraftCms\Cms\Release\Data\ReleaseSummaryData;
use CraftCms\Cms\Workflow\Data\WorkflowStageContext;
use CraftCms\Cms\Workflow\Data\WorkflowStageResult;
use CraftCms\Cms\Workflow\Enums\WorkflowTransition;
use CraftCms\Cms\Workflow\Exceptions\WorkflowException;
use CraftCms\Cms\Workflow\Models\WorkflowRun;
use CraftCms\Cms\Workflow\UserReview\UserReviewDecision;
use CraftCms\Cms\Workflow\UserReview\UserReviewStage;
use CraftCms\Cms\Workflow\Workflows;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class UserReviewController
{
    public function __construct(
        private readonly ElementRequest $request,
        private readonly Workflows $workflows,
        private readonly ElementEditorActions $editorActions,
    ) {}

    public function approve(WorkflowRun $workflowRun, string $stage): JsonResponse
    {
        return $this->decide($workflowRun, $stage, UserReviewDecision::Approved);
    }

    public function requestChanges(WorkflowRun $workflowRun, string $stage): JsonResponse
    {
        return $this->decide($workflowRun, $stage, UserReviewDecision::Rejected);
    }

    public function requestReview(WorkflowRun $workflowRun, string $stage): JsonResponse
    {
        $draft = $this->draft($workflowRun);

        $this->workflows->reportStageResult(
            runId: $workflowRun->id,
            stageUid: $stage,
            result: function (WorkflowStageContext $context): WorkflowStageResult {
                $component = $context->stage->component();
                if (! $component instanceof UserReviewStage) {
                    throw new WorkflowException('The current workflow stage does not accept user reviews.');
                }

                return $component->requestReviewAgain($context, $this->request->craftUser());
            },
            actor: $this->request->craftUser(),
            activityTransition: WorkflowTransition::RequestReview,
        );

        return $this->response($draft, t('Review requested.'));
    }

    private function decide(WorkflowRun $workflowRun, string $stage, UserReviewDecision $decision): JsonResponse
    {
        $draft = $this->draft($workflowRun);
        $data = $this->request->validate([
            'message' => [
                Rule::when($decision === UserReviewDecision::Rejected, 'required', 'nullable'),
                'string',
                'max:'.ActivityCommentRequest::MaxLength,
            ],
        ]);

        $message = $data['message'] ?? null;
        $transition = match ($decision) {
            UserReviewDecision::Approved => WorkflowTransition::Approve,
            UserReviewDecision::Rejected => WorkflowTransition::Reject,
        };

        $this->workflows->reportStageResult(
            runId: $workflowRun->id,
            stageUid: $stage,
            result: function (WorkflowStageContext $context) use ($decision, $message): WorkflowStageResult {
                $component = $context->stage->component();
                if (! $component instanceof UserReviewStage) {
                    throw new WorkflowException('The current workflow stage does not accept user reviews.');
                }

                return $component->decide($decision, $message, $context, $this->request->craftUser());
            },
            actor: $this->request->craftUser(),
            activityTransition: $transition,
            activityNote: trim((string) $message) ?: null,
        );

        return $this->response($draft, t('Review updated.'));
    }

    private function draft(WorkflowRun $workflowRun): ElementInterface
    {
        $element = $this->request->element();
        abort_unless($element instanceof ElementInterface && $element->getIsDraft(), Response::HTTP_BAD_REQUEST, 'A draft element is required.');

        if ($workflowRun->draftId !== $element->draftId) {
            throw new WorkflowException('This review could not be found.');
        }

        return $element;
    }

    private function response(ElementInterface $draft, string $message): JsonResponse
    {
        $review = $this->workflows->reviewData($draft, $this->request->craftUser());

        return new JsonResponse([
            'workflowReview' => $review,
            'editorActions' => $this->editorActions->for(
                element: $draft,
                canSave: $this->request->craftUser()->can('save', $draft),
                review: $review,
            ),
            'release' => $this->releaseState($draft),
            'message' => $message,
        ]);
    }

    /**
     * @return array{
     *     canAddToRelease: bool,
     *     canCreateRelease: bool,
     *     releaseOptions: list<ReleaseSummaryData>,
     * }|null
     */
    private function releaseState(ElementInterface $draft): ?array
    {
        if (! $draft instanceof Entry) {
            return null;
        }

        $viewModel = new EntryEditViewModel(
            entry: $draft,
            request: $this->request,
            canSave: $this->request->craftUser()->can('save', $draft),
        );

        return [
            'canAddToRelease' => $viewModel->canAddToRelease(),
            'canCreateRelease' => $viewModel->canCreateRelease(),
            'releaseOptions' => $viewModel->releaseOptions(),
        ];
    }
}
