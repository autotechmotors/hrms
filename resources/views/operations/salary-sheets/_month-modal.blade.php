<div class="modal fade" id="sgMonthViewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content sg-mmod-content">
            <div class="modal-header sg-mmod-head">
                <div>
                    <h5 class="modal-title" id="sgMonthModalTitle">{{ __('Monthly Salary Records') }}</h5>
                    <small class="sg-mmod-sub" id="sgMonthModalDates"></small>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
            </div>
            <div class="modal-body sg-mmod-body">
                <div class="sg-mmod-filters">
                    <div class="sg-field">
                        <label for="sgMonthDept">{{ __('Department') }}</label>
                        <select class="in" id="sgMonthDept">
                            <option value="">{{ __('All Departments') }}</option>
                        </select>
                    </div>
                    <div class="sg-field">
                        <label for="sgMonthEmp">{{ __('Employee') }}</label>
                        <select class="in" id="sgMonthEmp">
                            <option value="">{{ __('All Employees') }}</option>
                        </select>
                    </div>
                    <div class="sg-mmod-filter-act">
                        <button type="button" class="btn pr" id="sgMonthViewApply">
                            <x-i name="eye" :size="15" /> {{ __('View') }}
                        </button>
                    </div>
                </div>
                <div id="sgMonthModalResults">
                    <p class="sg-empty">{{ __('Loading monthly salary records...') }}</p>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Close') }}</button>
            </div>
        </div>
    </div>
</div>
