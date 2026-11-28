{{-- 編輯用戶頁（對應 UserController::edit），欄位在 users/_form.blade.php；另外附一個獨立的「重設密碼」表單。 --}}
{{-- （Blade 的基本觀念見 layouts/app.blade.php 檔頭。） --}}
@extends('layouts.app')

@section('title', __('users.form.edit_title'))

@section('content')
    <div class="page-narrow">
        <div class="page-header mb-3">
            <h1 data-modal-hide class="tb-title mb-0">{{ __('users.form.edit_title') }}</h1>
            <span class="text-muted small">
                {{ __('users.form.created_at') }}：{{ $user->created_at->format('Y-m-d H:i') }}
                {{ __('users.form.last_login_at') }}：{{ $user->last_login_at?->format('Y-m-d H:i') ?? __('users.never_logged_in') }}
            </span>
        </div>

        {{-- 表單送出到 PUT /users/{id}（UserController::update）。 --}}
        <form method="POST" action="{{ route('users.update', $user) }}">
            @csrf
            {{-- 用隱藏欄位把 POST 偽裝成 PUT（Laravel 的更新慣例）。 --}}
            @method('PUT')
            {{-- 引入共用的欄位表單。 --}}
            @include('users._form')
        </form>

        {{-- 重設密碼：獨立的表單，只改密碼，不會動到上面的其他資料。 --}}
        <form method="POST" action="{{ route('users.reset-password', $user) }}">
            @csrf
            {{-- 跟上面的「帳號資料」「聯絡與所屬」一樣：標題放在外框裡的標題列（底色填滿），下面是新密碼、確認密碼與說明文字。 --}}
            <div class="card shadow-sm mb-3">
                <h2 class="card-header bg-white form-section-title mb-0"><i class="bi bi-key me-2"></i>{{ __('users.form.section_reset_password') }}</h2>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="reset_password" class="form-label">{{ __('users.form.new_password') }} <span class="text-danger">*</span></label>
                            {{-- 新密碼（至少 8 碼）。 --}}
                            <input type="password" class="form-control" id="reset_password" name="password" autocomplete="new-password" required data-reveal>
                            <div class="form-text">{{ __('users.form.password_hint') }}</div>
                        </div>
                        <div class="col-md-6">
                            <label for="reset_password_confirmation" class="form-label">{{ __('users.form.password_confirmation') }} <span class="text-danger">*</span></label>
                            {{-- 確認新密碼：必須和上面一致。 --}}
                            <input type="password" class="form-control" id="reset_password_confirmation" name="password_confirmation" autocomplete="new-password" required data-reveal>
                        </div>
                    </div>
                    <div class="form-text mt-2">{{ __('users.form.reset_password_hint') }}</div>
                </div>
            </div>
            {{-- 送出重設密碼的按鈕（紅色邊框提醒這是會讓對方被強制登出的動作）：放在外框下面，外框只包密碼欄位與說明。 --}}
            <div class="d-flex justify-content-end mb-3">
                <button class="btn btn-danger" type="submit"><i class="bi bi-key me-1"></i>{{ __('users.actions.reset_password') }}</button>
            </div>
        </form>
    </div>
@endsection
