<div class="st-brand">
    <img class="brand-icon" src="{{ \App\Support\Brand::logoUrl() }}" alt="" width="56" height="56">
    <div class="st-brand-fields">
        <x-text-field
            name="company_name"
            :label="__('Company name')"
            :value="old('company_name', $company?->name)"
            required
            maxlength="120"
        />
        <label class="form-label" for="company_logo">{{ __('Logo') }}</label>
        <input class="form-control" id="company_logo" type="file" name="company_logo" accept="image/png,image/jpeg,image/webp">
        <p class="form-text">{{ __('PNG, JPG, or WebP. Up to 2 MB. A square picture fits best.') }}</p>
        @if(\App\Support\Brand::hasLogo())
            <label class="lv-check"><input type="checkbox" name="remove_logo" value="1"><span>{{ __('Remove logo and use the HRMS mark') }}</span></label>
        @endif
    </div>
</div>
