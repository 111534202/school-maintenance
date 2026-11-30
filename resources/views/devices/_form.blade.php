{{-- 新增、編輯設備共用的表單欄位（檔名開頭的底線代表「被別的檔案引入的片段」）。 --}}
{{-- 被 devices/create.blade.php 與 devices/edit.blade.php 用 @include 引入；編輯時會多一個 $device 變數帶入目前資料。 --}}
{{-- （Blade 的基本觀念見 layouts/app.blade.php 檔頭。） --}}
{{-- 表單防偽 token（CSRF）：Laravel 要求所有 POST 表單都要有。 --}}
@csrf
{{-- @isset：有傳 $device 進來（= 編輯）才加上 @method('PUT')，把 POST 偽裝成 PUT。 --}}
@isset($device)
    @method('PUT')
    {{-- 開頁當下的狀態與核心旗標：儲存時用來分辨「使用者有改」還是「畫面是舊的」（見 DeviceController::update）。 --}}
    <input type="hidden" name="original_status" value="{{ old('original_status', $device->status) }}">
    <input type="hidden" name="original_is_core" value="{{ old('original_is_core', (int) $device->is_core) }}">
@endisset

<div class="card shadow-sm">
<div class="card-header bg-white form-section-title"><i class="bi bi-pc-display me-2"></i>設備資料</div>
<div class="card-body p-4">
{{-- 基本資料、規格與保固、狀態放在同一頁（不分上一步／下一步），依序往下排。 --}}
<div class="row g-3">
    <div class="col-md-6">
        <label for="device_code" class="form-label">{{ __('devices.form.code') }} <span class="text-danger">*</span></label>
        {{-- 設備編號：整個系統不可重複，QR Code 網址就是用它。old(欄位, 預設值) 會在驗證失敗導回時帶回剛輸入的內容。 --}}
        {{-- 輸入框右邊的相機按鈕：掃 QR 或條碼，內容直接填進這個欄位（見 scanner/_camera）。 --}}
        <div class="input-group">
            <input type="text" id="device_code" name="device_code" class="form-control @error('device_code') is-invalid @enderror" value="{{ old('device_code', $device->device_code ?? '') }}" required>
            <button type="button" class="btn btn-outline-primary" data-scan-target="#device_code" data-scan-extract="device-code"
                data-scan-title="{{ __('scanner.button') }}：{{ __('devices.form.code') }}"
                title="{{ __('scanner.button') }}" aria-label="{{ __('scanner.button') }}"><i class="bi bi-upc-scan"></i></button>
        </div>
    </div>
    <div class="col-md-6">
        <label for="asset_code" class="form-label">{{ __('devices.form.asset_code') }}</label>
        {{-- 資產編號（選填，學校財產編號）。 --}}
        {{-- 輸入框右邊的相機按鈕：掃 QR 或條碼，內容直接填進這個欄位（見 scanner/_camera）。 --}}
        <div class="input-group">
            <input type="text" id="asset_code" name="asset_code" class="form-control @error('asset_code') is-invalid @enderror" value="{{ old('asset_code', $device->asset_code ?? '') }}">
            <button type="button" class="btn btn-outline-primary" data-scan-target="#asset_code"
                data-scan-title="{{ __('scanner.button') }}：{{ __('devices.form.asset_code') }}"
                title="{{ __('scanner.button') }}" aria-label="{{ __('scanner.button') }}"><i class="bi bi-upc-scan"></i></button>
        </div>
    </div>
    <div class="col-md-6">
        <label for="device_category_id" class="form-label">{{ __('devices.form.category') }} <span class="text-danger">*</span></label>
        {{-- 類別下拉選單（必選）。 --}}
        <select id="device_category_id" name="device_category_id" class="form-select @error('device_category_id') is-invalid @enderror" required>
            <option value="">{{ __('devices.form.please_select') }}</option>
            @foreach ($categories as $category)
                <option value="{{ $category->id }}" @selected(old('device_category_id', $device->device_category_id ?? '') == $category->id)>
                    {{ $category->name }}
                </option>
            @endforeach
        </select>
    </div>
    <div class="col-md-6">
        <label for="classroom_id" class="form-label">{{ __('devices.form.classroom') }} <span class="text-danger">*</span></label>
        {{-- 所在教室下拉選單（必選），顯示「教室代碼 - 教室名稱」。 --}}
        <select id="classroom_id" name="classroom_id" class="form-select @error('classroom_id') is-invalid @enderror" required>
            <option value="">{{ __('devices.form.please_select') }}</option>
            @foreach ($classrooms as $classroom)
                <option value="{{ $classroom->id }}" @selected(old('classroom_id', $device->classroom_id ?? '') == $classroom->id)>
                    {{ $classroom->classroom_code }} - {{ $classroom->name }}
                </option>
            @endforeach
        </select>
    </div>

    <div class="col-md-4">
        <label for="brand" class="form-label">{{ __('devices.form.brand') }}</label>
        {{-- 品牌（選填）。 --}}
        <input type="text" id="brand" name="brand" class="form-control @error('brand') is-invalid @enderror" value="{{ old('brand', $device->brand ?? '') }}">
    </div>
    <div class="col-md-4">
        <label for="model" class="form-label">{{ __('devices.form.model') }}</label>
        {{-- 型號（選填）。 --}}
        <input type="text" id="model" name="model" class="form-control @error('model') is-invalid @enderror" value="{{ old('model', $device->model ?? '') }}">
    </div>
    <div class="col-md-4">
        <label for="serial_number" class="form-label">{{ __('devices.form.serial_number') }}</label>
        {{-- 序號（選填）。 --}}
        {{-- 輸入框右邊的相機按鈕：掃 QR 或條碼，內容直接填進這個欄位（見 scanner/_camera）。 --}}
        <div class="input-group">
            <input type="text" id="serial_number" name="serial_number" class="form-control @error('serial_number') is-invalid @enderror" value="{{ old('serial_number', $device->serial_number ?? '') }}">
            <button type="button" class="btn btn-outline-primary" data-scan-target="#serial_number"
                data-scan-title="{{ __('scanner.button') }}：{{ __('devices.form.serial_number') }}"
                title="{{ __('scanner.button') }}" aria-label="{{ __('scanner.button') }}"><i class="bi bi-upc-scan"></i></button>
        </div>
    </div>
    <div class="col-md-4">
        <label for="warranty_end_date" class="form-label">{{ __('devices.form.warranty_end_date') }}</label>
        {{-- 保固期限（日期選擇器）；optional(...) 是「沒有資料也不要報錯」。 --}}
        <input type="date" id="warranty_end_date" name="warranty_end_date" class="form-control @error('warranty_end_date') is-invalid @enderror" value="{{ old('warranty_end_date', optional($device->warranty_end_date ?? null)->format('Y-m-d')) }}">
    </div>

    <div class="col-md-4">
        <label for="status" class="form-label">{{ __('devices.form.status') }} <span class="text-danger">*</span></label>
        {{-- 狀態下拉選單：選項來自 Device::STATUSES，顯示名稱用 Device::statusLabel() 轉成中文。 --}}
        @php($statusLocked = isset($device) && ($device->status ?? null) === 'retired')   {{-- 已淘汰是定案：狀態欄鎖住，不能改回其他狀態 --}}
        @if ($statusLocked)
            <input type="hidden" name="status" value="retired">
        @endif
        <select id="status" name="status" class="form-select @error('status') is-invalid @enderror" required @disabled($statusLocked)>
            @foreach (\App\Models\Device::STATUSES as $status)
                <option value="{{ $status }}" @selected(old('status', $device->status ?? 'normal') == $status)>{{ \App\Models\Device::statusLabel($status) }}</option>
            @endforeach
        </select>
        @if ($statusLocked)
            <div class="form-text">這台設備已淘汰，狀態不能再修改。</div>
        @endif
        @error('status')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-4 d-flex align-items-end">
        <div class="form-check">
            {{-- 「核心設備」核取方塊：勾選代表這台設備故障時會讓教室被標示為異常。 --}}
            <input type="checkbox" name="is_core" value="1" class="form-check-input" id="is_core"
                   @checked(old('is_core', $device->is_core ?? false))>
            <label class="form-check-label" for="is_core">{{ __('devices.form.is_core') }}</label>
        </div>
    </div>
</div>
</div>
</div>

{{-- 表單底部的「取消／儲存」按鈕（和用戶、部門主檔的表單一致）：在外框下面、靠右。 --}}
<div class="d-flex justify-content-end gap-2 mt-3">
    <a class="btn btn-outline-secondary" href="{{ route('devices.index') }}"><i class="bi bi-x-lg me-1"></i>{{ __('common.buttons.cancel') }}</a>
    <button class="btn btn-primary" type="submit"><i class="bi bi-check-lg me-1"></i>{{ __('common.buttons.save') }}</button>
</div>

{{-- 把設備改成「已淘汰」是定案、無法復原：送出前先跳出確認視窗，列出會一併中止的進行中項目。 --}}
@if (isset($device) && $device->exists && $device->status !== 'retired')
    <script>
        (function () {
            var select = document.getElementById('status');
            var form = select && select.form;
            if (!form) return;
            var impact = @json($retireImpact ?? ['repairs' => 0, 'orders' => 0, 'plans' => 0]);
            var attrs = ['data-confirm', 'data-confirm-title', 'data-confirm-ok', 'data-confirm-detail'];
            function sync() {
                if (select.value === 'retired') {
                    form.setAttribute('data-confirm', '設備淘汰後資料全部唯讀，不能再編輯、報修或建立保養工單，也無法改回其他狀態。這台設備進行中的項目會一併中止。');
                    form.setAttribute('data-confirm-title', '確認淘汰設備');
                    form.setAttribute('data-confirm-ok', '確認淘汰');
                    form.setAttribute('data-confirm-detail', JSON.stringify([
                        ['設備', @json($device->device_code)],
                        ['進行中的報修單', impact.repairs + ' 張（中止）'],
                        ['未完成的保養工單', impact.orders + ' 張（中止）'],
                        ['啟用中的保養計畫', impact.plans + ' 份（停用）']
                    ]));
                } else {
                    attrs.forEach(function (a) { form.removeAttribute(a); });
                }
            }
            select.addEventListener('change', sync);
            sync();
        })();
    </script>
@endif
