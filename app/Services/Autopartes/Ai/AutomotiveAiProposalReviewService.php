<?php

namespace App\Services\Autopartes\Ai;

use App\Models\AutomotiveAiProposal;
use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotivePart;
use App\Models\AutopartesModel;
use App\Models\User;
use App\Services\Autopartes\Meli\AutomotiveMeliCommercialValidator;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Validation\ValidationException;

/**
 * Revisión y aplicación selectiva campo por campo de propuestas (Groq o ChatGPT Plus).
 *
 * - Nunca sobrescribe campos previamente aprobados (approved_fields_json).
 * - Si la ficha cambió tras la exportación/generación (stale), exige confirmación explícita.
 * - Nunca marca commercial_status='ready' automáticamente.
 */
class AutomotiveAiProposalReviewService
{
    /** @var list<string> */
    public const APPLYABLE_FIELDS = [
        'commercial_title',
        'commercial_description',
        'candidate_brand',
        'candidate_manufacturer',
        'commercial_mpn',
        'meli_category_id',
    ];

    public function __construct(
        private readonly AutomotiveMeliCommercialValidator $commercialValidator,
    ) {}

    /**
     * @param  list<string>  $approvedFields
     * @param  list<string>  $rejectedFields
     * @return array{
     *     proposal: AutomotiveAiProposal,
     *     draft: AutomotiveMeliDraft,
     *     applied_fields: list<string>,
     *     skipped_approved_fields: list<string>
     * }
     */
    public function review(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveAiProposal $proposal,
        array $approvedFields,
        array $rejectedFields,
        bool $confirmStaleOverride,
        User $actor,
    ): array {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        if ((int) $proposal->branch_id !== (int) $branch->getKey() || (int) $proposal->automotive_part_id !== (int) $part->getKey()) {
            abort(404, 'La propuesta no corresponde a esta autoparte o sucursal.');
        }

        return AutopartesModel::transaction(function () use ($branch, $part, $proposal, $approvedFields, $rejectedFields, $confirmStaleOverride, $actor): array {
            $draft = AutomotiveMeliDraft::query()
                ->where('automotive_part_id', $part->getKey())
                ->where('branch_id', $branch->getKey())
                ->where('meli_account_scope', (int) $proposal->meli_account_scope)
                ->lockForUpdate()
                ->firstOrFail();

            $isStale = $proposal->status === AutomotiveAiProposal::STATUS_STALE
                || (int) $draft->draft_version !== (int) $proposal->base_draft_version;

            if ($isStale && ! $confirmStaleOverride) {
                $proposal->update(['status' => AutomotiveAiProposal::STATUS_STALE]);

                throw ValidationException::withMessages([
                    'confirm_stale_override' => 'La ficha cambió después de generar/exportar esta propuesta. Revise las diferencias actualizadas y confirme explícitamente para continuar.',
                ]);
            }

            $existingApprovedFields = is_array($draft->approved_fields_json) ? $draft->approved_fields_json : [];
            $diff = is_array($proposal->diff_json) ? $proposal->diff_json : [];
            $payload = is_array($proposal->payload_json) ? $proposal->payload_json : [];

            $applied = [];
            $skippedApproved = [];

            foreach ($approvedFields as $field) {
                if (! in_array($field, self::APPLYABLE_FIELDS, true)) {
                    continue;
                }

                // Protección estricta: nunca sobrescribir datos ya aprobados.
                if (in_array($field, $existingApprovedFields, true) || $draft->approved_at !== null) {
                    $skippedApproved[] = $field;

                    continue;
                }

                $proposedValue = $diff[$field]['proposed'] ?? ($payload[$field] ?? null);
                if ($proposedValue === null || $proposedValue === '') {
                    continue;
                }

                $draft->{$field} = $proposedValue;
                $applied[] = $field;
            }

            if ($applied !== []) {
                $draft->approved_fields_json = array_values(array_unique(array_merge($existingApprovedFields, $applied)));
                $draft->draft_version = ((int) $draft->draft_version) + 1;
                $draft->ai_status = AutomotiveMeliDraft::AI_PREPARED;
                $draft->commercial_status = AutomotiveMeliDraft::COMMERCIAL_IN_REVIEW;
                $draft->updated_by = (int) $actor->getKey();

                $eval = $this->commercialValidator->evaluate($branch, $part, $draft, $draft->meli_account_id, $actor);
                $draft->approval_status = $eval['approval_status'];
                $draft->save();
            }

            $allRejected = $applied === [] && $rejectedFields !== [];
            $proposal->status = match (true) {
                $allRejected => AutomotiveAiProposal::STATUS_REJECTED,
                $applied !== [] && $rejectedFields !== [] => AutomotiveAiProposal::STATUS_PARTIALLY_APPLIED,
                $applied !== [] => AutomotiveAiProposal::STATUS_APPLIED,
                default => $proposal->status,
            };
            $proposal->applied_fields_json = $applied;
            $proposal->reviewed_by = (int) $actor->getKey();
            $proposal->reviewed_at = now();
            $proposal->save();

            return [
                'proposal' => $proposal->fresh(),
                'draft' => $draft->fresh(),
                'applied_fields' => $applied,
                'skipped_approved_fields' => $skippedApproved,
            ];
        });
    }
}
