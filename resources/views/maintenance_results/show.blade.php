@extends('layouts.app')

@section('title', '保養結果詳細')

@section('content')
    @php [$resultText, $resultColor] = $result->resultLabel(); @endphp

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 data-modal-hide class="tb-title mb-0">保養結果詳細</h1>
    </div>

    <div class="card mb-3">
        <div class="card-header bg-white form-section-title"><i class="bi bi-clipboard me-2"></i>來源工單</div>
        <div class="card-body">
            <dl class="row mb-0">
                <dt class="col-sm-3">工單編號</dt>
                <dd class="col-sm-9"><span class="badge text-bg-{{ $order->sourceColor() }} fs-6">{{ $order->displayNumber() }}</span></dd>

                <dt class="col-sm-3">來源保養計畫</dt>
                <dd class="col-sm-9">@if ($order->maintenancePlan)@include('maintenance_orders._plan_name', ['plan' => $order->maintenancePlan])@else — @endif</dd>

                <dt class="col-sm-3">設備 / 類別</dt>
                <dd class="col-sm-9">@include('maintenance_orders._device_category', ['order' => $order])</dd>

                <dt class="col-sm-3">排定保養日期</dt>
                <dd class="col-sm-9">{{ $order->scheduled_date?->format('Y-m-d') ?? '—' }}</dd>
            </dl>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header bg-white form-section-title"><i class="bi bi-clipboard-check me-2"></i>保養結果</div>
        <div class="card-body">
            <dl class="row mb-0">
                <dt class="col-sm-3">結果</dt>
                <dd class="col-sm-9"><span class="badge text-bg-{{ $resultColor }}">{{ $resultText }}</span></dd>

                <dt class="col-sm-3">執行人</dt>
                <dd class="col-sm-9">{{ $result->executor?->name ?? '—' }}</dd>

                <dt class="col-sm-3">執行時間</dt>
                <dd class="col-sm-9">{{ $result->executed_at?->format('Y-m-d H:i') ?? '—' }}</dd>

                <dt class="col-sm-3">說明 / 備註</dt>
                <dd class="col-sm-9">{{ $result->note ?? '—' }}</dd>

                @if ($result->isNg())
                    <dt class="col-sm-3">轉報修狀態</dt>
                    <dd class="col-sm-9">
                        @if ($result->ng_conversion_status === \App\Models\MaintenanceResult::NG_CONVERSION_PENDING)
                            <span class="badge text-bg-warning">待轉報修（尚未建立報修單）</span>
                            @can('repairs.create')
                                <a class="btn btn-sm btn-primary ms-2" href="{{ route('repairs.create', ['from_result' => $result->id]) }}"><i class="bi bi-tools me-1"></i>建立報修單</a>
                            @endcan
                        @elseif ($result->ng_conversion_status === \App\Models\MaintenanceResult::NG_CONVERSION_CONVERTED)
                            <span class="badge text-bg-success">已轉報修</span>
                            {{-- 看不到這張報修單的人（例如沒被指派的維修人員）只顯示編號，不給點了會被擋的連結。 --}}
                            @if ($result->repairRequest && auth()->user()->can('view', $result->repairRequest))
                                <a href="{{ route('repairs.show', $result->repairRequest) }}">報修單 #{{ $result->repair_request_id }}</a>
                            @else
                                報修單 #{{ $result->repair_request_id }}
                            @endif
                        @else
                            @if ($result->ng_conversion_status === \App\Models\MaintenanceResult::NG_CONVERSION_NOT_APPLICABLE)
                                    <span class="badge text-bg-secondary">不建立報修單</span> 設備已淘汰或停用，不能報修
                                @else
                                    {{ $result->ng_conversion_status ?? '—' }}
                                @endif
                        @endif
                    </dd>
                @endif

                <dt class="col-sm-3">回報時間</dt>
                <dd class="col-sm-9">{{ $result->created_at?->format('Y-m-d H:i') }}</dd>
            </dl>
        </div>
    </div>

    {{-- 保養用料：一次用料跨兩個採購批次時會分成兩列，各自顯示那一批的單價（先進先出）。 --}}
    <div class="card mb-3">
        @php $canSeePrice = auth()->user()->can('parts.manage'); @endphp   {{-- 單價與小計屬於零件庫存的資料，只有有「零件庫存」權限的人看得到 --}}
        <div class="card-header bg-white form-section-title"><i class="bi bi-box-seam me-2"></i>使用零件</div>
        @if ($result->partUsages->isEmpty())
            <div class="card-body text-muted small">這次保養沒有使用零件。</div>
        @else
            <div class="table-responsive">
                <table class="tb-table align-middle mb-0">
                    <thead>
                        <tr><th>零件編號</th><th>零件</th><th class="text-end">數量</th>@if ($canSeePrice)<th class="text-end">單價</th><th class="text-end">小計</th>@endif</tr>
                    </thead>
                    <tbody>
                        @foreach ($result->partUsages as $usage)
                            <tr>
                                <td>{{ $usage->part?->part_code ?? '—' }}</td>
                                <td>{{ $usage->part?->name ?? '零件資料不存在' }}@if ($usage->part?->specification)（{{ $usage->part->specification }}）@endif</td>
                                <td class="text-end text-nowrap">{{ $usage->quantity }} {{ $usage->part?->unit }}</td>
                                @if ($canSeePrice)
                                    <td class="text-end">{{ $usage->unit_price === null ? '缺少單價' : 'NT$ ' . number_format($usage->unit_price) }}</td>
                                    <td class="text-end">{{ $usage->unit_price === null ? '—' : 'NT$ ' . number_format($usage->quantity * $usage->unit_price) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="card">
        <div class="card-header bg-white form-section-title"><i class="bi bi-paperclip me-2"></i>附件</div>
        <div class="card-body">
            {{-- 附件和報修共用同一套機制：檔案放私有磁碟，點下去先檢查權限（maintenance.view）才輸出。 --}}
            @forelse ($result->attachments as $attachment)
                <div class="d-flex align-items-center gap-2 mb-1">
                    <i class="bi bi-paperclip text-muted"></i>
                    <a href="{{ route('attachments.show', $attachment) }}" target="_blank" rel="noopener">{{ $attachment->file_name }}</a>
                    <span class="text-muted small">{{ $attachment->size_bytes >= 1048576 ? round($attachment->size_bytes / 1048576, 1) . ' MB' : max(1, round($attachment->size_bytes / 1024)) . ' KB' }}</span>
                </div>
            @empty
                <span class="text-muted small">這筆保養結果沒有附件。</span>
            @endforelse
        </div>
    </div>
@endsection
