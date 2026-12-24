@php $navGroups = \App\Support\Navigation::visible(auth()->user()); @endphp
<div class="logo"><img class="brand-icon" src="{{ \App\Support\Brand::logoUrl() }}" alt="" width="28" height="28"><span class="lb">{{ \App\Support\Brand::name() }}</span></div>
<nav class="nv" id="nv">
    @foreach($navGroups as $label => $links)
        <button class="gh" type="button"><span>{{ __($label) }}</span><x-i name="down" :size="12" /></button>
        <div class="ng">
            @foreach($links as $link)
                @if($link['page'] === 'employees')
                    <div class="nv-tree-wrap">
                        <div class="nv-tree-head">
                            <a class="ni {{ request()->routeIs(...$link['active']) ? 'on' : '' }}" href="{{ route($link['route']) }}" data-page="{{ $link['page'] }}"><x-i :name="$link['icon']" :size="17" /><span class="lb">{{ __($link['label']) }}</span></a>
                            <button type="button" class="nv-tree-btn" id="navEmpTreeToggle" aria-expanded="false" aria-label="{{ __('Toggle department tree') }}" title="{{ __('Departments & Roles') }}"><x-i name="down" :size="12" /></button>
                        </div>
                        <div
                            class="nv-tree"
                            id="navEmployeesTree"
                            data-url="{{ route('employees.sidebar-tree') }}"
                            data-all-url="{{ route('employees.index') }}"
                            data-all-label="{{ __('All Employees') }}"
                            data-active-label="{{ __('Active') }}"
                            data-inactive-label="{{ __('Inactive') }}"
                            data-loading-label="{{ __('Loading…') }}"
                            data-on-employees="{{ request()->routeIs('employees.index') ? '1' : '0' }}"
                            data-active-role="{{ request()->routeIs('employees.*') ? (string) request('role_id') : '' }}"
                            data-active-dept="{{ request()->routeIs('employees.*') ? (string) request('department_id') : '' }}"
                            data-active-blocked="{{ request()->routeIs('employees.*') ? (string) request('blocked') : '' }}"
                            hidden
                        ></div>
                    </div>
                @else
                    <a class="ni {{ request()->routeIs(...$link['active']) ? 'on' : '' }}" href="{{ route($link['route']) }}" data-page="{{ $link['page'] }}"><x-i :name="$link['icon']" :size="17" /><span class="lb">{{ __($link['label']) }}</span></a>
                @endif
            @endforeach
        </div>
    @endforeach
</nav>
