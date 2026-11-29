{{-- 新增報修頁（對應 RepairRequestController::create / store）。三個區塊：設備（可掃描條碼或 QR 自動帶入）、問題描述、附件。 --}}
{{-- 掃描與自動帶入的 JavaScript 在 repairs/_device-scan.blade.php，掃描時呼叫 RepairRequestController::deviceLookup 查設備。 --}}
{{-- （Blade 的基本觀念見 layouts/app.blade.php 檔頭。） --}}
{{-- 套用主版面。 --}}
@extends('layouts.app')

@section('title', __('repair_requests.create.title'))

@section('content')
    <div class="page-narrow">
        <h1 data-modal-hide class="tb-title mb-3">{{ __('repair_requests.create.title') }}</h1>

        {{-- 從知識庫「仍無法排除，前往報修」過來時，顯示提示（說明已看過哪篇文章）。 --}}
        @if ($fromKnowledgeBase)
            <div class="alert alert-warning d-flex gap-2 align-items-start">
                <i class="bi bi-info-circle mt-1"></i>
                <div>{{ __('repair_requests.create.from_kb_notice', ['title' => $fromKnowledgeBase->title]) }}</div>
            </div>
        @endif

        {{-- 表單送出到 POST /repairs（RepairRequestController::store）。enctype="multipart/form-data" 是上傳檔案的表單必備設定，少了它附件會送不出去。 --}}
        <form method="POST" action="{{ route('repairs.store') }}" enctype="multipart/form-data">
            {{-- 表單防偽 token（CSRF）：Laravel 要求所有 POST 表單都要有。 --}}
            @csrf

            {{-- 區塊一：設備。掃描或輸入設備條碼，JS 會自動查詢並帶入設備資訊與標題建議，
                 device_id 是真正寫進資料庫的外鍵；沒有條碼的設備才需要自己填文字描述。 --}}
            <div class="card shadow-sm mb-3">
                <div class="card-header bg-white form-section-title"><i class="bi bi-pc-display me-2"></i>{{ __('repair_requests.create.section_device') }}</div>
                <div class="card-body">
                    <label for="device_code_input" class="form-label">{{ __('repair_requests.create.device_code_label') }}</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-upc-scan"></i></span>
                        {{-- 設備條碼輸入框：手動輸入或用掃描器輸入，離開欄位時會自動查詢設備（見 _device-scan）。 --}}
                        <input type="text" class="form-control" id="device_code_input" autocomplete="off"
                            placeholder="{{ __('repair_requests.create.device_code_placeholder') }}"
                            value="{{ $device->device_code ?? '' }}">
                        {{-- 用手機／筆電鏡頭掃描設備上的 QR 或條碼貼紙。 --}}
                        <button type="button" class="btn btn-outline-primary" id="scan_camera_btn"
                            data-scan-target="#device_code_input" data-scan-title="{{ __('repair_requests.create.scan_title') }}"
                            title="{{ __('repair_requests.create.scan_button') }}" aria-label="{{ __('repair_requests.create.scan_button') }}">
                            <i class="bi bi-camera"></i>
                        </button>
                    </div>
                    <div class="form-text">{{ __('repair_requests.create.device_code_hint') }}</div>
                    {{-- 查不到設備時顯示的紅字錯誤（預設隱藏，由 JavaScript 控制顯示）。 --}}
                    <div id="device_lookup_error" class="text-danger small mt-2" style="display:none;">
                        <i class="bi bi-exclamation-circle me-1"></i><span id="device_lookup_error_text" data-default-text="{{ __('repair_requests.create.device_lookup_error') }}">{{ __('repair_requests.create.device_lookup_error') }}</span>
                    </div>
                    {{-- 查到設備時顯示的綠色確認框（預設隱藏；從設備入口頁帶 ?device= 過來時一開始就會顯示）。 --}}
                    <div id="device_display" class="alert alert-success py-2 mt-3 mb-0" style="{{ $device ? '' : 'display:none;' }}">
                        <i class="bi bi-check-circle me-1"></i>{{ __('repair_requests.create.device_display_label') }}<strong id="device_display_text">{{ $device?->device_code }} {{ $device?->category?->name }} {{ $device?->brand }} {{ $device?->model }}（{{ $device?->classroom?->name ?? $device?->classroom?->classroom_code }}）</strong>
                    </div>
                    {{-- 隱藏欄位：真正送給後端的設備編號（JavaScript 查到設備後會填入）。 --}}
                    @if ($ngResult)
                        {{-- 從保養「待轉報修」帶過來：送出後這張報修單會記回那筆保養結果。 --}}
                        <input type="hidden" name="maintenance_result_id" value="{{ $ngResult->id }}">
                    @endif
                    <input type="hidden" id="device_id" name="device_id" value="{{ $device->id ?? '' }}">

                    <hr class="my-4">

                    <div class="row g-3">
                        <div class="col-md-7">
                            <label for="device_note" class="form-label">{{ __('repair_requests.create.device_note_label') }}</label>
                            {{-- 沒有條碼的設備：手動描述設備與地點，當作後備資料。 --}}
                            <input type="text" class="form-control @error('device_note') is-invalid @enderror" id="device_note" name="device_note" value="{{ old('device_note') }}">
                            {{-- 設備條碼、設備位置／描述、設備地點三項都沒填時的提醒（至少要填一項，才找得到是哪裡的設備）。 --}}
                            @error('device_note')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-5 position-relative">
                            {{-- 設備地點：只能從現有教室選（可輸入關鍵字搜尋），掃描設備時會自動帶入設備所在的教室。 --}}
                            @php
                                $selectedClassroom = $classrooms->firstWhere('id', (int) old('classroom_id', $device?->classroom_id));
                            @endphp
                            <label for="classroom_search" class="form-label">{{ __('repair_requests.create.location_label') }}</label>
                            <input type="text" id="classroom_search" class="form-control @error('classroom_id') is-invalid @enderror"
                                placeholder="選擇或輸入教室名稱、代碼" autocomplete="off" role="combobox" aria-autocomplete="list"
                                aria-controls="classroom_options" aria-expanded="false"
                                value="{{ $selectedClassroom ? $selectedClassroom->name . '（' . $selectedClassroom->classroom_code . '）' : '' }}">
                            <input type="hidden" id="classroom_id" name="classroom_id" value="{{ $selectedClassroom?->id }}">
                            <div id="classroom_options" class="list-group position-absolute shadow-sm" role="listbox"
                                style="display:none; z-index:1050; max-height:240px; overflow-y:auto; left:calc(var(--bs-gutter-x) * .5); right:calc(var(--bs-gutter-x) * .5);">
                                @foreach ($classrooms as $classroom)
                                    <button type="button" class="list-group-item list-group-item-action text-start" role="option"
                                        data-id="{{ $classroom->id }}"
                                        data-search="{{ mb_strtolower($classroom->name . ' ' . $classroom->classroom_code) }}"
                                        data-label="{{ $classroom->name }}（{{ $classroom->classroom_code }}）">{{ $classroom->name }}（{{ $classroom->classroom_code }}）</button>
                                @endforeach
                                <div id="classroom_no_results" class="list-group-item text-muted" style="display:none;">找不到符合的教室</div>
                            </div>
                            @error('classroom_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                        </div>
                    </div>
                    <div class="form-text mt-2">{{ __('repair_requests.create.device_note_hint') }}</div>
                </div>
            </div>

            {{-- 區塊二：問題描述 --}}
            <div class="card shadow-sm mb-3">
                <div class="card-header bg-white form-section-title"><i class="bi bi-exclamation-triangle me-2"></i>{{ __('repair_requests.create.section_issue') }}</div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label for="title" class="form-label">{{ __('repair_requests.create.title_label') }} <span class="text-danger">*</span></label>
                            {{-- 報修標題：預設值依序是 ① 驗證失敗帶回的內容 ② 知識庫文章標題 ③ 依設備自動建議的標題（教室 + 類別 + 故障）。 --}}
                            <input type="text" class="form-control" id="title" name="title"
                                value="{{ old('title', $ngPrefill['title'] ?? $fromKnowledgeBase?->title ?? ($device ? trim(($device->classroom->classroom_code ?? '') . ' ' . ($device->category->name ?? '') . '故障') : '')) }}" required>
                        </div>
                        <div class="col-12">
                            <label for="description" class="form-label">{{ __('repair_requests.create.description_label') }} <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="description" name="description" rows="5" required>{{ old('description', $ngPrefill['description'] ?? ($fromKnowledgeBase ? __('repair_requests.create.description_prefill', ['title' => $fromKnowledgeBase->title]) : '')) }}</textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="impact_level" class="form-label">{{ __('repair_requests.create.impact_level_label') }} <span class="text-danger">*</span></label>
                            {{-- 影響程度：輕微／中等／嚴重（預設中等）。 --}}
                            <select class="form-select" id="impact_level" name="impact_level" required>
                                <option value="low" @selected(old('impact_level') === 'low')>{{ __('repair_requests.impact_level.low') }}</option>
                                <option value="medium" @selected(old('impact_level', 'medium') === 'medium')>{{ __('repair_requests.impact_level.medium') }}</option>
                                <option value="high" @selected(old('impact_level') === 'high')>{{ __('repair_requests.impact_level.high') }}</option>
                            </select>
                        </div>
                        <div class="col-md-6 d-flex align-items-end">
                            {{-- 核取方塊沒勾時瀏覽器不會送出欄位，靠這個隱藏欄位確保一定送出 0 或 1。 --}}
                            <input type="hidden" name="is_class_affected" value="0">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" role="switch" id="is_class_affected" name="is_class_affected" value="1"
                                    {{ old('is_class_affected') ? 'checked' : '' }}>
                                <label class="form-check-label" for="is_class_affected">{{ __('repair_requests.create.affects_class_label') }}</label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- 區塊三：附件 --}}
            <div class="card shadow-sm mb-3">
                <div class="card-header bg-white form-section-title"><i class="bi bi-paperclip me-2"></i>{{ __('repair_requests.create.section_attachments') }}</div>
                <div class="card-body">
                    <label for="attachments" class="form-label">{{ __('repair_requests.create.attachments_label') }}</label>
                    {{-- 附件：可一次選多個檔案（欄位名稱以 [] 結尾 = 陣列）；accept 只是提示瀏覽器的檔案類型，真正的限制（最多 5 個、加起來 5 MB）在後端 StoreRepairRequestRequest（App\Support\AttachmentLimit）。 --}}
                    <input type="file" class="form-control" id="attachments" name="attachments[]" multiple data-compress-images accept="{{ \App\Support\AttachmentLimit::ACCEPT }}" data-max-files="{{ \App\Support\AttachmentLimit::MAX_FILES }}" data-max-total-mb="{{ \App\Support\AttachmentLimit::MAX_TOTAL_KB / 1024 }}">
                </div>
            </div>

            <div class="d-flex justify-content-end gap-2">
                <a class="btn btn-outline-secondary" href="{{ route('repairs.index') }}"><i class="bi bi-x-lg me-1"></i>{{ __('common.buttons.cancel') }}</a>
                <button class="btn btn-primary" type="submit"><i class="bi bi-send me-1"></i>{{ __('repair_requests.create.submit') }}</button>
            </div>
        </form>
    </div>

    {{-- 引入「掃描設備條碼」的視窗與 JavaScript。 --}}
    @include('repairs._device-scan')

    <script>
    // 設備地點選擇器：輸入關鍵字篩選教室，或點開清單直接選；只能選清單裡的教室（和空間預約相同）。
    document.addEventListener('DOMContentLoaded', function () {
        const search = document.getElementById('classroom_search');
        const hidden = document.getElementById('classroom_id');
        const list = document.getElementById('classroom_options');
        const noResults = document.getElementById('classroom_no_results');
        const options = Array.from(list.querySelectorAll('button[data-id]'));

        function closeList() { list.style.display = 'none'; search.setAttribute('aria-expanded', 'false'); }

        function filter() {
            const keyword = search.value.trim().toLowerCase();
            let shown = 0;
            options.forEach(function (option) {
                const matched = !keyword || option.dataset.search.includes(keyword) || option.dataset.label.toLowerCase().includes(keyword);
                option.style.display = matched ? '' : 'none';
                if (matched) { shown++; }
            });
            noResults.style.display = shown === 0 ? '' : 'none';
            list.style.display = '';
            search.setAttribute('aria-expanded', 'true');
        }

        // 給條碼查詢用：查到設備後自動帶入它所在的教室。
        window.setRepairClassroom = function (id, label) {
            hidden.value = id;
            search.value = label;
            search.classList.remove('is-invalid');
        };

        search.addEventListener('focus', filter);
        search.addEventListener('input', function () { hidden.value = ''; filter(); });
        search.addEventListener('blur', function () {
            closeList();
            if (!hidden.value) { search.value = ''; }   // 沒有從清單選就清掉，避免看起來像選好了
        });
        search.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') { closeList(); }
            if (event.key === 'Enter') {
                event.preventDefault();
                const first = options.find(function (o) { return o.style.display !== 'none'; });
                if (first) { window.setRepairClassroom(first.dataset.id, first.dataset.label); closeList(); }
            }
        });
        options.forEach(function (option) {
            option.addEventListener('mousedown', function (event) {
                event.preventDefault();
                window.setRepairClassroom(option.dataset.id, option.dataset.label);
                closeList();
            });
        });
    });
    </script>
@endsection
