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

            {{-- 報修時沒有設備：維修人員要補選維修的設備，或勾選「此設備沒有編號」（例如電燈、門窗這類沒有設備編號的東西）才能送出。
                 可輸入設備編號、類別、教室搜尋，只能從清單裡選（報修教室的設備排在前面）；送出後報修單會記上這台設備。
                 照 feature/inventory-on-integrate-all 的做法，另外多了「此設備沒有編號」的勾選框，所以設備不再是一律必填。 --}}
            @if ($repairRequest->device_id === null)
                @php
                    $selectedDevice = $devices->firstWhere('id', (int) old('device_id'));
                    $deviceLabel = fn ($d) => $d->device_code . '（' . trim(($d->category?->name ?? '') . ' ' . ($d->classroom?->name ?? '')) . '）';
                @endphp
                <div class="card shadow-sm mb-3">
                    <div class="card-header bg-white form-section-title"><i class="bi bi-pc-display me-2"></i>維修的設備</div>
                    <div class="card-body">
                        <div class="position-relative">
                            <label for="device_search" class="form-label">設備 <span class="text-danger">*</span></label>
                            <input type="text" id="device_search" class="form-control @error('device_id') is-invalid @enderror" @unless (old('no_device_code')) required @endunless @disabled(old('no_device_code'))
                                placeholder="輸入設備編號、類別或教室搜尋" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false"
                                value="{{ $selectedDevice ? $deviceLabel($selectedDevice) : '' }}">
                            <input type="hidden" id="device_id" name="device_id" autocomplete="off" value="{{ $selectedDevice?->id }}">
                            <div id="device_options" class="list-group position-absolute w-100 shadow-sm" role="listbox" style="display:none; z-index:1050; max-height:240px; overflow-y:auto;">
                                @foreach ($devices as $device)
                                    <button type="button" class="list-group-item list-group-item-action text-start" role="option"
                                        data-id="{{ $device->id }}" data-label="{{ $deviceLabel($device) }}"
                                        data-search="{{ mb_strtolower($deviceLabel($device) . ' ' . $device->brand . ' ' . $device->model . ' ' . $device->asset_code) }}">{{ $deviceLabel($device) }}</button>
                                @endforeach
                                <div id="device_no_results" class="list-group-item text-muted" style="display:none;">找不到符合的設備</div>
                            </div>
                            <div class="form-text">報修時沒有掃到設備（{{ $repairRequest->device_note ?: ($repairRequest->locationLabel() ?? '未填寫位置') }}），請補上實際維修的設備。</div>
                            @error('device_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                        </div>
                        {{-- 設備真的沒有編號：勾選後不用選設備（設備欄停用並清空），報修單維持沒有設備。 --}}
                        <div class="form-check mt-3">
                            <input class="form-check-input" type="checkbox" id="no_device_code" name="no_device_code" value="1" @checked(old('no_device_code'))>
                            <label class="form-check-label" for="no_device_code">此設備沒有編號（例如電燈、門窗），不補選設備</label>
                        </div>
                    </div>
                </div>
                <script>
                // 維修的設備選擇器：輸入關鍵字篩選，或點開清單直接選；只能選清單裡的設備（沒選就清空）。
                document.addEventListener('DOMContentLoaded', function () {
                    const search = document.getElementById('device_search');
                    const hidden = document.getElementById('device_id');
                    const list = document.getElementById('device_options');
                    const noResults = document.getElementById('device_no_results');
                    const options = Array.from(list.querySelectorAll('button[data-id]'));
                    function closeList() { list.style.display = 'none'; search.setAttribute('aria-expanded', 'false'); }
                    function choose(option) { hidden.value = option.dataset.id; search.value = option.dataset.label; search.classList.remove('is-invalid'); closeList(); }
                    function filter() {
                        const keyword = hidden.value ? '' : search.value.trim().toLowerCase();
                        let shown = 0;
                        options.forEach(function (option) {
                            const matched = !keyword || option.dataset.search.includes(keyword);
                            option.style.display = matched ? '' : 'none';
                            if (matched) { shown++; }
                        });
                        noResults.style.display = shown === 0 ? '' : 'none';
                        list.style.display = '';
                        search.setAttribute('aria-expanded', 'true');
                    }
                    search.addEventListener('focus', filter);
                    search.addEventListener('input', function () { hidden.value = ''; filter(); });
                    search.addEventListener('blur', function () { closeList(); if (!hidden.value) { search.value = ''; } });
                    search.addEventListener('keydown', function (event) {
                        if (event.key === 'Escape') { closeList(); }
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            const first = options.find(function (o) { return o.style.display !== 'none'; });
                            if (first) { choose(first); }
                        }
                    });
                    options.forEach(function (option) { option.addEventListener('mousedown', function (event) { event.preventDefault(); choose(option); }); });
                    // 勾「此設備沒有編號」：設備欄停用、清空、不再必填；取消勾選就恢復必填。
                    const noCode = document.getElementById('no_device_code');
                    noCode.addEventListener('change', function () {
                        search.disabled = noCode.checked;
                        search.required = !noCode.checked;
                        if (noCode.checked) { hidden.value = ''; search.value = ''; search.classList.remove('is-invalid'); closeList(); }
                    });
                });
                </script>
            @endif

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
