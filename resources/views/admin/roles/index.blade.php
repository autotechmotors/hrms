@extends('layouts.app')
@section('title', __('Roles'))
@section('content')
    <div class="rl-board">
        <div class="ph">
            <div>
                <h1>{{ __('Roles') }}</h1>
                <p>{{ __(':count roles · parent / child flags drive employee reporting and Gate Pass', ['count' => $stats['total']]) }}</p>
            </div>
            <div class="ac">
                @permission('roles.create')
                    <a class="btn pr" href="{{ route('roles.create') }}"><x-i name="plus" :size="14" />{{ __('Add role') }}</a>
                @endpermission
            </div>
        </div>

        <div class="lv-stats g c4">
            <div class="card kp">
                <small>{{ __('Roles') }}</small>
                <b>{{ $stats['total'] }}</b>
                <span>{{ __('In this company') }}</span>
            </div>
            <div class="card kp">
                <small>{{ __('Active') }}</small>
                <b>{{ $stats['active'] }}</b>
                <span>{{ __('Shown on employee form') }}</span>
            </div>
            <div class="card kp">
                <small>{{ __('Has parent') }}</small>
                <b>{{ $stats['parent'] }}</b>
                <span>{{ __('Parent select required') }}</span>
            </div>
            <div class="card kp">
                <small>{{ __('Has child') }}</small>
                <b>{{ $stats['child'] }}</b>
                <span>{{ __('Appear in parent list') }}</span>
            </div>
        </div>

        <div data-live-list="roles" data-page="{{ $roles->currentPage() }}" data-last="{{ $roles->lastPage() }}">
        <div class="rl-grid" data-list-rows>
            @if($roles->isEmpty())
                <div class="card cb empty-state rl-empty" data-list-empty>
                    <h3>{{ __('No roles yet') }}</h3>
                    <p>{{ __('Add a role to set parent / child rules and permissions.') }}</p>
                </div>
            @endif
            @foreach ($roles as $role)
                <article class="rl-card {{ $role->is_active ? '' : 'is-off' }}">
                    <a class="rl-card-main" href="{{ $canEdit ? route('roles.edit', $role) : route('roles.index') }}">
                        <span class="rl-ico"><x-i name="shield" :size="18" /></span>
                        <span class="rl-copy">
                            <span class="rl-title">
                                <b>{{ $role->name }}</b>
                                <span class="b {{ $role->is_active ? 'ok' : '' }}">{{ $role->is_active ? __('Active') : __('Inactive') }}</span>
                            </span>
                            @if($role->is_system)
                                <small>{{ __('System') }}</small>
                            @endif
                            @if($role->description)
                                <span>{{ $role->description }}</span>
                            @endif
                        </span>
                    </a>
                    <div class="rl-facts">
                        <div>
                            <dt>{{ __('Parent') }}</dt>
                            <dd class="{{ $role->has_parent ? 'is-on' : '' }}">{{ $role->has_parent ? __('On') : __('Off') }}</dd>
                        </div>
                        <div>
                            <dt>{{ __('Child') }}</dt>
                            <dd class="{{ $role->has_child ? 'is-on' : '' }}">{{ $role->has_child ? __('On') : __('Off') }}</dd>
                        </div>
                        <div>
                            <dt>{{ __('MFA') }}</dt>
                            <dd class="{{ $role->requires_mfa ? 'is-on' : '' }}">{{ $role->requires_mfa ? __('On') : __('Off') }}</dd>
                        </div>
                        <div>
                            <dt>{{ __('People') }}</dt>
                            <dd>{{ $role->employees_count }}</dd>
                        </div>
                    </div>
                    <footer class="rl-foot">
                        <span>{{ __(':count permissions', ['count' => $role->permissions_count]) }}</span>
                        <div class="rl-foot-actions el-ops">
                            @if($canEdit)
                                <a class="ib" href="{{ route('roles.edit', $role) }}" title="{{ __('Edit') }}" aria-label="{{ __('Edit') }}"><x-i name="pen" :size="15" /></a>
                            @endif
                            @php
                                $peopleOnRole = max((int) $role->employees_count, (int) ($role->users_count ?? 0));
                                $deleteMsg = $peopleOnRole > 0
                                    ? __('Delete :name? :count people will move to the Employee role.', ['name' => $role->name, 'count' => $peopleOnRole])
                                    : __('Delete :name?', ['name' => $role->name]);
                            @endphp
                            <form method="post" action="{{ route('roles.destroy', $role) }}" data-confirm="{{ $deleteMsg }}">
                                @csrf @method('delete')
                                <button class="ib er" type="submit" title="{{ __('Delete') }}" aria-label="{{ __('Delete') }}"><x-i name="trash" :size="15" /></button>
                            </form>
                        </div>
                    </footer>
                </article>
            @endforeach
        </div>

        @include('partials.list-footer', ['paginator' => $roles])
        </div>
    </div>
@endsection