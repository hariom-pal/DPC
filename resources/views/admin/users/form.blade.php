@extends('layouts.admin')

@section('title', $user->exists ? __('ui.screen.edit_account') : __('ui.screen.provision_account'))

@section('content')
    <h1 class="h4 mb-3">{{ $user->exists ? __('ui.screen.edit_account') : __('ui.screen.provision_account') }}</h1>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            @unless ($user->exists)
                <p class="text-muted small">{{ __('admin.users.form.a_temporary_password_is_generated_and_sent_to_th') }}</p>
            @endunless

            <form method="POST" action="{{ $user->exists ? route('admin.users.update', $user) : route('admin.users.store') }}">
                @csrf
                @if ($user->exists) @method('PUT') @endif

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label" for="name">{{ __('ui.name') }}</label>
                        <input type="text" class="form-control @error('name') is-invalid @enderror" id="name" name="name" value="{{ old('name', $user->name) }}" required @if ($user->exists) readonly @endif>
                        @if ($user->exists)
                            <div class="form-text"><a href="{{ route('admin.users.identity', $user) }}">{{ __('identity.name_via_identity') }}</a></div>
                        @endif
                        @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    @unless ($user->exists)
                        <div class="col-12">
                            @include('partials.identity-fields', ['dob' => null, 'gender' => null, 'required' => false])
                        </div>
                    @endunless
                    {{-- The Commission's roles only, and no department (2026-12-08): an officer
                         belongs to no department and is added by a Department Admin with
                         personal details only; the AO or AH role comes with an
                         allotment. An officer's account shows no role here. --}}
                    @if ($givesRole)
                        <div class="col-md-6 mb-3">
                            <label class="form-label" for="role">{{ __('ui.role') }}</label>
                            <select class="form-select @error('role') is-invalid @enderror" id="role" name="role" required>
                                <option value="">{{ __('ui.select') }}</option>
                                @foreach ($roles as $role)
                                    <option value="{{ $role->value }}" @selected(old('role', $currentRole) === $role->value)>{{ $role->label() }}</option>
                                @endforeach
                            </select>
                            @error('role')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text">{{ __('admin.users.form.officers_by_department_admin') }}</div>
                        </div>
                    @endif
                    <div class="col-md-5 mb-3">
                        <label class="form-label" for="email">{{ __('admin.users.form.email_gov_in') }}</label>
                        <input type="email" class="form-control @error('email') is-invalid @enderror" id="email" name="email" value="{{ old('email', $user->email) }}" required>
                        @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label" for="mobile">{{ __('ui.mobile') }}</label>
                        <input type="text" maxlength="10" class="form-control @error('mobile') is-invalid @enderror" id="mobile" name="mobile" value="{{ old('mobile', $user->mobile) }}" required>
                        @error('mobile')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    {{-- No post for an AO or AH (2026-12-14). --}}
                    @if ($asksPost)
                    <div class="col-md-3 mb-3">
                        <label class="form-label" for="designation_id">{{ __('ui.designation') }}</label>
                        {{-- The Administrator's Designation master (2026-11-05). --}}
                        <select class="form-select @error('designation_id') is-invalid @enderror" id="designation_id" name="designation_id">
                            <option value="">{{ __('ui.none') }}</option>
                            @foreach ($designations as $designation)
                                <option value="{{ $designation->id }}" @selected(old('designation_id', $user->designation_id) == $designation->id)>{{ $designation->name }}</option>
                            @endforeach
                        </select>
                        @error('designation_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    @endif
                </div>

                <button type="submit" class="btn btn-success">{{ $user->exists ? __('ui.save') : __('ui.screen.provision') }}</button>
                <a href="{{ route('admin.users.index') }}" class="btn btn-outline-secondary">{{ __('ui.cancel') }}</a>
            </form>
        </div>
    </div>
@endsection
