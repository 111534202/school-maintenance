{{-- 維修填單頁（對應 RepairLogController::create / store）：維修人員處理完填故障原因、處置方式、起訖時間、使用備品與照片。 --}}
{{-- 送出後案件狀態自動從「處理中」變成「待驗收」。（Blade 的基本觀念見 layouts/app.blade.php 檔頭。） --}}
{{-- 套用主版面。 --}}
{{-- 維修填單頁：維修原因、處置方式、起訖時間、備品明細與附件。 --}}
@extends('layouts.app')

@section('title', __('repair_logs.create_title'))

@section('content')
    <div class="page-narrow">
        <h1 data-modal-hide class="tb-title mb-1">
            {{ __('repair_logs.create_title') }}
        </h1>

        <p class="text-muted mb-4">
            {{ __('repair_logs.case_line', [
                'title' => $repairRequest->title,
                'location' => $repairRequest->device->device_code
                    ?? $repairRequest->device_note
                    ?? $repairRequest->locationLabel()
                    ?? __('repair_logs.not_filled_location')
            ]) }}
        </p>

        <form method="POST"
              action="{{ route('repair-logs.store', $repairRequest) }}"
              enctype="multipart/form-data">
            @csrf

            <div class="card shadow-sm mb-3">
                <div class="card-header bg-white form-section-title"><i class="bi bi-wrench-adjustable me-2"></i>維修處理資料</div>
                <div class="card-body">

                    <div class="row g-3">
                        <div class="col-12">
                            <label for="cause" class="form-label">
                                {{ __('repair_logs.form.cause') }} <span class="text-danger">*</span>
                            </label>
                            <textarea
                                class="form-control @error('cause') is-invalid @enderror"
                                id="cause"
                                name="cause"
                                rows="3"
                                required>{{ old('cause') }}</textarea>
                            @error('cause')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="col-12">
                            <label for="resolution" class="form-label">
                                {{ __('repair_logs.form.resolution') }} <span class="text-danger">*</span>
                            </label>
                            <textarea
                                class="form-control @error('resolution') is-invalid @enderror"
                                id="resolution"
                                name="resolution"
                                rows="3"
                                required>{{ old('resolution') }}</textarea>
                            @error('resolution')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="col-md-6">
                            <label for="started_at" class="form-label">
                                {{ __('repair_logs.form.started_at') }} <span class="text-danger">*</span>
                            </label>
                            <input
                                type="datetime-local"
                                class="form-control @error('started_at') is-invalid @enderror"
                                id="started_at"
                                name="started_at"
                                min="{{ $repairRequest->created_at?->format('Y-m-d\TH:i') }}"
                                max="{{ now()->format('Y-m-d\TH:i') }}"
                                value="{{ old('started_at') }}"
                                required>
                            @error('started_at')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="col-md-6">
                            <label for="ended_at" class="form-label">
                                {{ __('repair_logs.form.ended_at') }} <span class="text-danger">*</span>
                            </label>
                            <input
                                type="datetime-local"
                                class="form-control @error('ended_at') is-invalid @enderror"
                                id="ended_at"
                                name="ended_at"
                                min="{{ $repairRequest->created_at?->format('Y-m-d\TH:i') }}"
                                max="{{ now()->format('Y-m-d\TH:i') }}"
                                value="{{ old('ended_at') }}"
                                required>
                            @error('ended_at')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                </div>
            </div>

            {{-- 正式零件使用明細：預設沒有任何一列，按「新增使用紀錄」才加一列（選擇器見 parts/_usage-picker）。 --}}
            <div class="card shadow-sm mb-3">
                <div class="card-header bg-white form-section-title"><i class="bi bi-box-seam me-2"></i>零件使用明細</div>
                <div class="card-body">

                    @include('parts._usage-picker', ['parts' => $parts])
                </div>
            </div>

            {{-- 保留舊的備品文字備註，不作為正式扣庫存依據 --}}
            <div class="card shadow-sm mb-3">
                <div class="card-header bg-white form-section-title"><i class="bi bi-paperclip me-2"></i>備註與附件</div>
                <div class="card-body">
                    <div class="mb-3">
                        <label for="parts_used_note" class="form-label">
                            {{ __('repair_logs.form.parts_used_note') }}
                        </label>

                        <input
                            type="text"
                            class="form-control @error('parts_used_note') is-invalid @enderror"
                            id="parts_used_note"
                            name="parts_used_note"
                            value="{{ old('parts_used_note') }}">

                        <div class="form-text">
                            可填寫其他備註；正式零件庫存請使用上方明細。
                        </div>

                        @error('parts_used_note')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>

                    <div>
                        <label for="attachments" class="form-label">
                            {{ __('repair_logs.form.attachments') }}
                        </label>

                        <input
                            type="file"
                            class="form-control @error('attachments') is-invalid @enderror"
                            id="attachments"
                            name="attachments[]"
                            multiple
                            accept="{{ \App\Support\AttachmentLimit::ACCEPT }}"
                            data-compress-images
                            data-max-files="{{ \App\Support\AttachmentLimit::MAX_FILES }}" data-max-total-mb="{{ \App\Support\AttachmentLimit::MAX_TOTAL_KB / 1024 }}">

                        <div class="form-text">
                            {{ \App\Support\AttachmentLimit::hint() }}。
                        </div>

                        @error('attachments')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror

                        @foreach (old('attachments', []) as $index => $unused)
                            @error("attachments.$index")
                                <div class="text-danger small">{{ $message }}</div>
                            @enderror
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="d-flex justify-content-end gap-2">
                <a
                    class="btn btn-outline-secondary"
                    href="{{ route('repairs.show', $repairRequest) }}">
                    <i class="bi bi-x-lg me-1"></i>{{ __('common.buttons.cancel') }}
                </a>

                <button class="btn btn-primary" type="submit">
                    <i class="bi bi-send me-1"></i>{{ __('repair_logs.submit') }}
                </button>
            </div>
        </form>
    </div>

    {{-- 開始、結束時間的「最晚時間」跟著伺服器現在的時間走（不能晚於送出的那一刻）。 --}}
    @include('partials.live-max-now', ['selectors' => ['#started_at', '#ended_at']])
@endsection
