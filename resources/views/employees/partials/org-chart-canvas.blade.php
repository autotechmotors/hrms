<div class="oc-canvas" id="ocCanvas" data-total="{{ $total }}">
    @if($roots === [])
        <div class="oc-empty">
            <strong>{{ __('No people in this view') }}</strong>
            <p>{{ __('Try another department, or add reporting parents on employee profiles.') }}</p>
        </div>
    @else
        <div class="oc-stage" id="ocStage">
            <div class="oc-world" id="ocWorld">
                <div class="oc-forest">
                    @foreach($roots as $root)
                        @include('employees.partials.org-node', ['node' => $root, 'depth' => 0])
                    @endforeach
                </div>
            </div>
        </div>
        <div class="oc-zoom" role="group" aria-label="{{ __('Zoom') }}">
            <button type="button" class="oc-zbtn" data-oc-zoom="fit" aria-label="{{ __('Fit chart') }}">Fit</button>
            <button type="button" class="oc-zbtn" data-oc-zoom="in" aria-label="{{ __('Zoom in') }}"><x-i name="plus" :size="16" /></button>
            <button type="button" class="oc-zbtn" data-oc-zoom="out" aria-label="{{ __('Zoom out') }}"><x-i name="minus" :size="16" /></button>
            <button type="button" class="oc-zbtn" data-oc-zoom="reset" aria-label="{{ __('Reset zoom') }}"><x-i name="reset" :size="16" /></button>
        </div>
    @endif
</div>
