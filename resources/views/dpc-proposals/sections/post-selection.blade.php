{{-- Selection of Posts (PPT S14, reviewed at S21). Shared by the proposal detail screen and the AH review walkthrough. --}}
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body">
                    <h2 class="h6">{{ __('dpc.sections.post_selection.post_selection') }}</h2>
                    <dl class="row mb-0">
                        <dt class="col-sm-3">{{ __('ui.type_of_dpc') }}</dt><dd class="col-sm-9">{{ $proposal->dpcType->name_en }}</dd>
                        {{-- Each post with **its own** Class and Pay Scale.

                             Eligibility for this promotion is judged on the officer's
                             current post, so the feeder's figures are the ones a
                             reader checks a candidate against — and they are read
                             from that post's own Department Post Mapping rather than
                             from the proposal, which carries the promotion post's. --}}
                        <dt class="col-sm-3">{{ __('ui.post_from') }}</dt>
                        <dd class="col-sm-9">
                            {{ __('ui.post_with_class', ['post' => $proposal->promotionFromPost->name, 'class' => $proposal->promotionFromPost->class_level->value]) }}
                            @if ($proposal->promotionFromPost->payScale)
                                — {{ $proposal->promotionFromPost->payScale->label }}
                            @endif
                        </dd>
                        <dt class="col-sm-3">{{ __('ui.post_to') }}</dt>
                        <dd class="col-sm-9">
                            {{ __('ui.post_with_class', ['post' => $proposal->promotionToPost->name, 'class' => $proposal->promotionToPost->class_level->value]) }}
                            @if ($proposal->payScale) — {{ $proposal->payScale->label }} @endif
                        </dd>
                        <dt class="col-sm-3">{{ __('ui.dpc_year') }}</dt><dd class="col-sm-9">{{ $proposal->dpc_year ?? '—' }}</dd>
                        {{-- Rule 1.5: effective from 1 January of the DPC year. --}}
                        <dt class="col-sm-3">{{ __('dpc.sections.post_selection.effective_date') }}</dt>
                        <dd class="col-sm-9" id="proposal-effective-date">{{ __('dpc.sections.post_selection.effective_date_value', ['date' => $proposal->effectiveDate()->format('d-m-Y'), 'end' => '31-12-'.$proposal->effectiveDate()->year]) }}</dd>
                        @if ($proposal->promotion_duration_years !== null)
                            {{-- Removed by the CGPSC (2026-12-06); an older proposal's record only. --}}
                            <dt class="col-sm-3">{{ __('ui.promotion_duration') }}</dt>
                            <dd class="col-sm-9">{{ __('ui.n_years', ['count' => $proposal->promotion_duration_years]) }}</dd>
                        @endif
                        @if ($proposal->preDpcProposal)
                            <dt class="col-sm-3">{{ __('dpc.sections.post_selection.sanctioned_by') }}</dt>
                            <dd class="col-sm-9">
                                {{ $proposal->preDpcProposal->pre_dpc_number }}
                                {{ __('dpc.sections.post_selection.pre_dpc_go', ['go' => $proposal->preDpcProposal->government_order_number ?? __('dpc.sections.post_selection.go_not_recorded')]) }}
                            </dd>
                        @endif
                        @if ($proposal->promotionCrRule)
                            @php
                                // The rule as this DPC follows it: its CR count and qualifying total are the DPC's (2026-12-08).
                                $crRule = $proposal->promotionCrRule->forDpc($proposal->cr_years, $proposal->qualifying_total);
                            @endphp
                            <dt class="col-sm-3">{{ __('dpc.calculation_rules.fixed_rule_label') }}</dt>
                            <dd class="col-sm-9" id="fixed-promotion-rule" data-rule-id="{{ $crRule->id }}">
                                {{ __('dpc.calculation_rules.fixed_rule', [
                                    'from' => $crRule->from_class, 'to' => $crRule->to_class, 'since' => $crRule->effective_from_year,
                                    'cr' => $crRule->cr_years, 'total' => $crRule->qualifying_total ?? '—', 'bonus' => $crRule->tribal_bonus,
                                ]) }}
                                @if ($crRule->tribal_bonus > 0 && $crRule->tribal_bonus_basis !== 'officer' && $crRule->tribal_bonus_grades !== null)
                                    ({{ __('admin.promotion_rules.tribal_value_grades', ['grades' => implode(', ', $crRule->tribal_bonus_grades)]) }})
                                @elseif ($crRule->tribal_bonus > 0 && $crRule->tribal_bonus_basis !== 'officer' && $crRule->tribal_bonus_skips_extremes)
                                    ({{ __('admin.promotion_rules.tribal_value_skips') }})
                                @endif
                            </dd>
                        @endif
                        {{-- Generated, never typed (change item 12). --}}
                        <dt class="col-sm-3">{{ __('ui.proposal_date') }}</dt><dd class="col-sm-9">{{ $proposal->proposal_date->format('d-m-Y') }}</dd>
                        <dt class="col-sm-3">{{ __('dpc.sections.post_selection.legal_stay') }}</dt><dd class="col-sm-9">{{ $proposal->legal_stay ? __('ui.yes') : __('ui.no') }}</dd>
                        {{-- The number is issued at creation and never changes; the
                             revision is which attempt at this proposal is being read
                             (change item 18). --}}
                        <dt class="col-sm-3">{{ __('dpc.sections.post_selection.dpc_number') }}</dt>
                        <dd class="col-sm-9"><strong>{{ $proposal->dpc_code ?? '—' }}</strong></dd>
                        <dt class="col-sm-3">{{ __('dpc.sections.post_selection.revision') }}</dt>
                        <dd class="col-sm-9">{{ $proposal->revision_number }}</dd>
                        {{-- Only once forwarded to CGPSC: after the Secretary's return, or while
                             pending with the Secretary, the AH's earlier approval is not the
                             proposal's state (2026-11-15). --}}
                        @if ($proposal->approved_at && $proposal->forwarded_at && ! in_array($proposal->status, [\App\Domain\Dpc\Enums\DpcProposalStatus::Draft, \App\Domain\Dpc\Enums\DpcProposalStatus::Submitted, \App\Domain\Dpc\Enums\DpcProposalStatus::PendingSecretary, \App\Domain\Dpc\Enums\DpcProposalStatus::Returned], true))
                            <dt class="col-sm-3">{{ __('ui.approved') }}</dt>
                            <dd class="col-sm-9">{{ __('dpc.sections.post_selection.approved_and_forwarded', [
                                'at' => $proposal->approved_at->format('d-m-Y H:i'),
                                'actor' => $proposal->approver?->name,
                                'id' => $proposal->signature_id,
                                'forwarded' => $proposal->forwarded_at?->format('d-m-Y H:i'),
                            ]) }}</dd>
                        @endif
                    </dl>
                </div>
            </div>

