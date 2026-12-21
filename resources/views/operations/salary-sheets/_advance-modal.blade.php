<div class="modal fade" id="sgAdvModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="sgAdvForm">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title">{{ __('Confirm Advance Deduction') }}</h5>
                    <p class="sg-modal-sub" id="sgAdvName">{{ __('One advance on this salary sheet.') }}</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
            </div>
            <div class="modal-body">
                <label class="d-block mb-3">
                    <span>{{ __('New monthly deduction') }}</span>
                    <input class="in form-control" type="number" name="amount" min="0" step="0.01" required>
                </label>
                <div class="sg-adv-confirm" id="sgAdvConfirm"></div>
                <label class="d-block mt-3" id="sgAdvReasonWrap">
                    <span>{{ __('Reason') }}</span>
                    <select class="in form-control mb-2" name="reason_pick">
                        <option value="">{{ __('Choose a reason') }}</option>
                        <option value="Employee requested partial deduction.">{{ __('Employee requested partial deduction.') }}</option>
                        <option value="Financial difficulty.">{{ __('Financial difficulty.') }}</option>
                        <option value="Management decision.">{{ __('Management decision.') }}</option>
                        <option value="Recovery postponed to next month.">{{ __('Recovery postponed to next month.') }}</option>
                        <option value="other">{{ __('Other') }}</option>
                    </select>
                    <textarea class="in form-control" name="reason_other" rows="2" maxlength="500" placeholder="{{ __('Write the reason') }}" hidden></textarea>
                </label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                <button type="submit" class="btn pr">{{ __('Confirm & Save') }}</button>
            </div>
        </form>
    </div>
</div>
