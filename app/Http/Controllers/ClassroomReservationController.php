<?php

namespace App\Http\Controllers;

use App\Exports\TableExport;
use App\Models\Classroom;
use App\Models\ClassroomReservation;
use App\Models\Major;
use App\Services\AuditLogger;
use App\Support\ReservationExportColumns;
use App\Services\ClassroomRepairNotices;
use App\Services\ReservationReviewService;
use App\Services\Timetable\TimetableProvider;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class ClassroomReservationController extends Controller
{
    /**
     * 空間申請（選單上唯一的入口）：
     * - 有審核權限（reservations.manage）的人：全部申請列表（全部／未審核／已審核、搜尋、分頁），點一筆在對話框打開「預約詳細」審核；
     *   右上角「空間預約」換到有課表的申請頁，「我的申請」在對話框打開自己的申請。
     * - 沒有審核權限的人：直接是有課表的申請頁，下方是「我的申請」（跟空間預約頁相同）。
     */
    public function index(Request $request, ReservationReviewService $reviewService)
    {
        if (! $request->user()->hasPermission('reservations.manage')) {
            return $this->create($request, $reviewService);
        }

        // 和已核准時段重疊的待審核節次先自動拒絕，列表上的狀態才會正確。
        $reviewService->sweep();

        $query = ClassroomReservation::with(['requester', 'classroom', 'slots'])
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")   // 未審核的排前面
            ->orderByDesc('created_at');

        // 搜尋：一個輸入框，可以輸入申請狀態、送出時間、教室、申請班級、申請人、申請時段（日期或節次）的任何一段文字。
        $request->validate(['keyword' => ['nullable', 'string', 'max:100']]);
        $this->applyKeyword($query, trim((string) $request->input('keyword')));

        // 列表上方三張統計卡：全部／未審核／已審核（套用搜尋條件後、統計卡篩選前計算）。
        $counts = [
            'all' => (clone $query)->count(),
            'pending' => (clone $query)->where('status', ClassroomReservation::STATUS_PENDING)->count(),
        ];
        $counts['reviewed'] = $counts['all'] - $counts['pending'];

        // 申請狀態篩選：pending＝未審核（主控台「空間預約待審核」卡片連過來）；reviewed＝已審核。
        $status = $request->query('status');
        if ($status === 'pending') {
            $query->where('status', ClassroomReservation::STATUS_PENDING);
        } elseif ($status === 'reviewed') {
            $query->where('status', '<>', ClassroomReservation::STATUS_PENDING);
        }
        // 只看還有沒開始節次的待審核申請（?upcoming=1，通知鈴鐺連過來；和鈴鐺數字同一個定義）。
        if ($request->boolean('upcoming')) {
            $query->awaitingReview();
        }

        $reservations = $query->paginate(15)->withQueryString();

        $exportReservations = $this->exportPreview($request);

        return view('reservations.index', compact('reservations', 'counts', 'exportReservations'));
    }

    /**
     * 匯出 Excel（GET /reservations/export）：匯出「目前搜尋與狀態篩選」下的空間申請（不分頁）。
     * 有審核權限的人匯出全部申請；其他人只匯出自己提出的申請；寫一筆操作紀錄。
     * 匯出前的預覽視窗（見 reservations/_export-modal）可以勾選要匯出的欄位（columns[]）與申請（ids[]）；
     * 沒帶這兩個參數就是匯出全部欄位、全部申請。
     */
    public function export(Request $request)
    {
        $request->validate([
            'keyword' => ['nullable', 'string', 'max:100'],
            'columns' => ['nullable', 'array'],
            'columns.*' => ['string'],
            'ids' => ['nullable', 'array'],
            'ids.*' => ['integer'],
        ]);

        $query = $this->exportQuery($request);
        if ($request->filled('ids')) {
            $query->whereIn('id', $request->input('ids'));   // 勾選的申請；範圍不會超出上面的搜尋與權限條件
        }
        $columns = ReservationExportColumns::pick($request->input('columns'));

        $rows = $query->get()->map(function (ClassroomReservation $r) use ($columns) {
            $values = ReservationExportColumns::values($r);

            return array_map(fn (string $key) => $values[$key], array_keys($columns));
        })->all();

        $file = '空間申請-' . now()->format('Ymd-His') . '.xlsx';
        AuditLogger::log('downloaded', null, ['file' => $file, 'rows' => count($rows), 'columns' => array_keys($columns)], "匯出空間申請 {$file}（" . count($rows) . ' 筆）');

        return Excel::download(new TableExport('空間申請', array_values($columns), $rows), $file);
    }

    /**
     * 匯出（與預覽）的查詢：有審核權限的人看全部，其他人只有自己提出的；再套用網址上的關鍵字與「未審核／已審核」篩選。
     *
     * @return \Illuminate\Database\Eloquent\Builder<ClassroomReservation>
     */
    private function exportQuery(Request $request)
    {
        $query = ClassroomReservation::with(['requester', 'classroom', 'slots', 'reviewer'])->orderByDesc('created_at');
        if (! $request->user()->hasPermission('reservations.manage')) {
            $query->where('requester_id', $request->user()->id);
        }
        $this->applyKeyword($query, trim((string) $request->input('keyword')));
        if ($request->query('status') === 'pending') {
            $query->where('status', ClassroomReservation::STATUS_PENDING);
        } elseif ($request->query('status') === 'reviewed') {
            $query->where('status', '<>', ClassroomReservation::STATUS_PENDING);
        }
        if ($request->boolean('upcoming')) {
            $query->awaitingReview();
        }

        return $query;
    }

    /**
     * 匯出預覽視窗要列的申請（最多 500 筆，超過請先用搜尋縮小範圍）。
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, ClassroomReservation>
     */
    private function exportPreview(Request $request)
    {
        return $this->exportQuery($request)->limit(500)->get();
    }

    /**
     * 空間申請的關鍵字搜尋（符合任一項就列出）：
     * 申請狀態（待審核／未審核、已核准、已拒絕、部分核准、已審核）、送出時間（2026-11-06、2026/11/06 13:24）、
     * 教室名稱或代碼、申請班級、申請人、申請時段（日期，或「第 6 節」「早自習」）。
     */
    private function applyKeyword($query, string $keyword): void
    {
        if ($keyword === '') {
            return;
        }

        $like = '%' . $keyword . '%';
        $dateLike = '%' . str_replace('/', '-', $keyword) . '%';   // 2026/11/06 也能找
        $statuses = collect([
            ClassroomReservation::STATUS_PENDING => ['待審核', '未審核'],
            ClassroomReservation::STATUS_APPROVED => ['已核准', '核准', '已審核'],
            ClassroomReservation::STATUS_REJECTED => ['已拒絕', '拒絕', '已審核'],
            ClassroomReservation::STATUS_PARTIALLY_APPROVED => ['部分核准', '已審核'],
        ])->filter(fn ($words) => collect($words)->contains(fn ($word) => str_contains($word, $keyword) || str_contains($keyword, $word)))->keys()->all();
        $period = match (true) {
            str_contains($keyword, '早自習') => 0,
            (bool) preg_match('/第\s*(\d+)\s*節/u', $keyword, $m) => (int) $m[1],
            default => null,
        };

        $query->where(function ($q) use ($like, $dateLike, $statuses, $period) {
            $q->where('class_name', 'like', $like)
                ->orWhere('created_at', 'like', $dateLike)
                ->orWhereHas('requester', fn ($u) => $u->where('name', 'like', $like))
                ->orWhereHas('classroom', fn ($c) => $c->where('name', 'like', $like)->orWhere('classroom_code', 'like', $like))
                ->orWhereHas('slots', fn ($slot) => $slot->where('reservation_date', 'like', $dateLike));
            if ($statuses) {
                $q->orWhereIn('status', $statuses);
            }
            if ($period !== null) {
                $q->orWhereHas('slots', fn ($slot) => $slot->where('period_number', $period));
            }
        });
    }

    /**
     * 預約詳細頁：教室、預約日期、使用時段、用途、審核人與審核時間；
     * 有預約管理權限的人可以在這裡逐節審核（或整筆同意／拒絕）。申請人本人也可以看自己的申請。
     */
    public function show(Request $request, ClassroomReservation $reservation, ReservationReviewService $reviewService)
    {
        $canManage = $request->user()->hasPermission('reservations.manage');
        abort_unless($canManage || $reservation->requester_id === $request->user()->id, 403);

        $reviewService->sweep();
        $reservation->refresh()->load(['classroom', 'requester', 'reviewer', 'slots']);

        // 審核參考：同意後，其他申請裡會被自動拒絕的時段（哪個班級、哪天第幾節；整筆制的申請整筆拒絕）。
        $autoRejectPreview = $canManage && ! $reservation->isReviewed()
            ? $reviewService->autoRejectPreview($reservation)
            : [];

        // 教室目前在等待維修的設備（審核時參考）；暫停預約時不能核准。
        $repairNotices = ClassroomRepairNotices::for([$reservation->classroom_id], withTitles: $request->user()->hasPermission('reservations.manage'))[$reservation->classroom_id] ?? [];
        $classroomSuspended = ClassroomRepairNotices::isSuspended((int) $reservation->classroom_id);

        return view('reservations.show', compact('reservation', 'canManage', 'repairNotices', 'classroomSuspended', 'autoRejectPreview'));
    }

    /**
     * 顯示新增預約表單。
     * 所有啟用中的教室都可以選、可以查詢課表；暫停預約的教室（核心設備等待維修）不能送出申請。
     */
    public function create(Request $request, ReservationReviewService $reviewService)
    {
        // 下方「我的申請」只給沒有審核權限的人（有權限的人在空間申請右上角按「我的申請」）。
        $reviewService->sweep();
        $showMine = ! $request->user()->hasPermission('reservations.manage');
        $myReservations = $showMine ? $this->myReservations($request)->fragment('my-requests') : null;

        $classrooms = Classroom::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        // 每間教室目前在等待維修的設備，以及哪些教室暫停預約；選好教室後在畫面上提醒。
        $repairNotices = ClassroomRepairNotices::for($classrooms->pluck('id'), withTitles: $request->user()->hasPermission('reservations.manage'));
        $suspendedIds = ClassroomRepairNotices::suspendedIds($classrooms->pluck('id'));

        $majors = $this->majorOptions();

        $exportReservations = $showMine ? $this->exportPreview($request) : collect();

        return view('reservations.create', compact('classrooms', 'repairNotices', 'suspendedIds', 'myReservations', 'showMine', 'majors', 'exportReservations'));
    }

    /** 我的申請（有審核權限的人從空間申請右上角打開的對話框；?modal=1）。 */
    public function mine(Request $request, ReservationReviewService $reviewService)
    {
        $reviewService->sweep();

        return view('reservations.mine', ['myReservations' => $this->myReservations($request)]);
    }

    /**
     * 「科系 → 年級 → 班級」下拉選單的資料（只列啟用中的科系；驗證失敗導回時，原本選的科系即使已停用也保留）。
     *
     * @return list<array{id: int, name: string, abbreviation: string, grade_count: int, class_count: int}>
     */
    private function majorOptions(): array
    {
        return Major::forSelect((int) old('major_id'))
            ->get(['id', 'name', 'abbreviation', 'grade_count', 'class_count'])
            ->map(fn (Major $m) => ['id' => $m->id, 'name' => $m->name, 'abbreviation' => $m->abbreviation, 'grade_count' => $m->grade_count, 'class_count' => $m->class_count])
            ->values()
            ->all();
    }

    /** 自己提出的申請：待審核的在前、新的在前，每頁 10 筆。 */
    private function myReservations(Request $request)
    {
        return ClassroomReservation::query()
            ->with(['classroom', 'slots'])
            ->where('requester_id', $request->user()->id)
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')
            ->paginate(10, ['*'], 'my_page')
            ->withQueryString();
    }

    /**
     * 免登入查詢課表（GET /schedule）：沿用空間預約頁面，但不顯示「我的申請」、不能送出申請。
     * 已登入的人直接導到空間預約。
     */
    public function browse(Request $request)
    {
        if ($request->user()) {
            return redirect()->route('reservations.create');
        }

        $classrooms = Classroom::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        // 報修提醒（黃色）與暫停預約（紅色）一樣顯示：讓人知道為什麼不能預約。
        // 不帶報修單標題（使用者自由填寫的文字，不對未登入的人公開；同步 integrate/all f3a55bf）。
        $repairNotices = ClassroomRepairNotices::for($classrooms->pluck('id'), withTitles: false);
        $suspendedIds = ClassroomRepairNotices::suspendedIds($classrooms->pluck('id'));

        return view('reservations.create', [
            'classrooms' => $classrooms,
            'repairNotices' => $repairNotices,
            'suspendedIds' => $suspendedIds,
            'myReservations' => null,
            'guest' => true,
            'majors' => $this->majorOptions(),
        ]);
    }

    /**
     * 儲存預約申請，並檢查是否與既有申請撞期。
     */
    public function store(Request $request)
    {
        $submittedSlots = $request->input('slots');

        // 表單上的日期／開始／結束欄位只用來驗證與「沒有選時段時當成一個時段」，不會存進申請本身
        // （使用時間只存在時段明細）。一次選多個時段（可跨日）時，拿最早的那一個時段來驗證，
        // 不能拿第一個時段的開始配最後一個時段的結束，否則跨日選取會被誤判成「結束時間早於開始時間」。
        if (is_array($submittedSlots) && count($submittedSlots) > 0) {
            $validSlots = array_values(array_filter($submittedSlots, fn ($slot) => is_array($slot)
                && is_string($slot['reservation_date'] ?? null)
                && is_string($slot['start_time'] ?? null)));

            if ($validSlots !== []) {
                usort($validSlots, fn ($a, $b) => [$a['reservation_date'], $a['start_time']] <=> [$b['reservation_date'], $b['start_time']]);
                $firstSlot = $validSlots[0];

                $request->merge([
                    'reservation_date' => $firstSlot['reservation_date'],
                    'start_time' => $firstSlot['start_time'],
                    'end_time' => $firstSlot['end_time'] ?? null,
                ]);
            }
        }

        $validated = $request->validate([
            'classroom_id' => ['required', 'integer', 'exists:classrooms,id'],
            // 班級：科系主檔有啟用中的科系時，用「科系 → 年級 → 班級」下拉選單（major_id、class_grade、class_section），
            // class_name 由系統組成（例如資一忠），不信任前端送來的文字；科系主檔還是空的時才允許自己輸入班級名稱。
            'class_name' => ['required_without:major_id', 'nullable', 'string', 'max:100'],
            'major_id' => ['nullable', 'integer', Rule::exists('majors', 'id')->where('is_active', true)],
            'class_grade' => ['required_with:major_id', 'nullable', 'integer', 'min:1', 'max:' . Major::MAX_GRADES],
            'class_section' => ['required_with:major_id', 'nullable', 'integer', 'min:1', 'max:' . count(Major::SECTION_NAMES)],
            'reservation_date' => ['required', 'date', 'after_or_equal:today'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'slots' => ['sometimes', 'array', 'min:1'],
            'slots.*.reservation_date' => ['required', 'date', 'after_or_equal:today'],
            'slots.*.start_time' => ['required', 'date_format:H:i'],
            'slots.*.end_time' => ['required', 'date_format:H:i'],
            'slots.*.period_number' => ['nullable', 'integer', 'min:0'],   // 早自習為 0、午休為空
            'purpose' => ['nullable', 'string', 'max:255'],
            'is_all_or_nothing' => ['nullable', 'boolean'],   // 其中一節無法借用就整筆不要
        ]);

        // 班級名稱：選了科系就由系統組成；科系主檔已經有啟用中的科系卻沒選（例如繞過畫面直接送出）一律擋下。
        if (! empty($validated['major_id'])) {
            $major = Major::query()->findOrFail($validated['major_id']);
            if (! $major->hasClass((int) $validated['class_grade'], (int) $validated['class_section'])) {
                return back()->withInput()->withErrors(['class_section' => '「' . $major->name . '」沒有這個年級或班級，請重新選擇。']);
            }
            $validated['class_name'] = $major->classLabel((int) $validated['class_grade'], (int) $validated['class_section']);
        } elseif (Major::query()->where('is_active', true)->exists()) {
            return back()->withInput()->withErrors(['major_id' => '請選擇科系、年級與班級。']);
        }

        $slots = $validated['slots'] ?? [[
            'reservation_date' => $validated['reservation_date'],
            'start_time' => $validated['start_time'],
            'end_time' => $validated['end_time'],
            'period_number' => null,
        ]];

        // 有節次編號的時段，起訖時間一律以課表設定為準：否則可以送「第 1 節」卻帶 00:00–23:59，
        // 審核畫面只顯示節次，實際卻占用整天。
        $periods = collect((array) config('timetable.periods'))->whereNotNull('period_number')->keyBy('period_number');

        foreach ($slots as $index => $slot) {
            if (($slot['period_number'] ?? null) === null || $slot['period_number'] === '') {
                continue;   // 沒有節次（例如午休）：畫面會直接顯示起訖時間，看得到實際占用多久
            }

            $period = $periods->get((int) $slot['period_number']);

            if (! $period) {
                return back()->withInput()->with('error', '選到的節次不存在，請重新選擇。');
            }

            $slots[$index]['start_time'] = $period['start_time'];
            $slots[$index]['end_time'] = $period['end_time'];
        }

        $uniqueSlots = [];

        foreach ($slots as $slot) {
            // 不能預約已經開始（或已經過去）的時段：今天的節次，開始時間必須晚於現在。
            if (
                $slot['reservation_date'] === now()->toDateString()
                && substr((string) $slot['start_time'], 0, 5) <= now()->format('H:i')
            ) {
                return back()
                    ->withInput()
                    ->with('error', '不能預約已經過去的時段（' . $slot['reservation_date'] . ' ' . substr((string) $slot['start_time'], 0, 5) . '），請重新選擇。');
            }

            if (
                strtotime($slot['end_time']) <= strtotime($slot['start_time'])
            ) {
                return back()
                    ->withInput()
                    ->with('error', '每個時段的結束時間都必須晚於開始時間。');
            }

            $key = implode('|', [
                $slot['reservation_date'],
                $slot['start_time'],
                $slot['end_time'],
            ]);

            if (isset($uniqueSlots[$key])) {
                return back()
                    ->withInput()
                    ->with('error', '選到重複的時段，請重新確認。');
            }

            $uniqueSlots[$key] = $slot;
        }

        $slots = array_values($uniqueSlots);

        $result = DB::transaction(function () use (
            $validated,
            $slots,
            $request
        ) {
            $classroom = Classroom::query()
                ->whereKey($validated['classroom_id'])
                ->lockForUpdate()
                ->first();

            if (! $classroom || ! $classroom->is_active) {
                return ['type' => 'unavailable'];
            }

            // 教室被標成設備異常（核心設備維修處理中／停用）：暫停預約，不能送出。
            if (ClassroomRepairNotices::isSuspended($classroom->id)) {
                return ['type' => 'suspended'];
            }


            // 自己已經送過同一班、同樣時段、還在等審核的申請（例如開了兩個分頁）：不再建一筆。
            // 上面已鎖住教室列，兩個請求同時到也會排隊檢查。
            $key = fn (string $date, string $start, string $end) => $date . ' ' . substr($start, 0, 5) . '-' . substr($end, 0, 5);
            $wanted = collect($slots)->map(fn (array $slot) => $key($slot['reservation_date'], $slot['start_time'], $slot['end_time']))->sort()->values()->all();
            $alreadySent = ClassroomReservation::query()->with('slots')
                ->where('requester_id', $request->user()->id)
                ->where('classroom_id', $classroom->id)
                ->where('class_name', $validated['class_name'])
                ->where('status', ClassroomReservation::STATUS_PENDING)
                ->get()
                ->contains(fn (ClassroomReservation $sent) => $sent->slots
                    ->map(fn ($s) => $key($s->reservation_date->toDateString(), (string) $s->start_time, (string) $s->end_time))
                    ->sort()->values()->all() === $wanted);
            if ($alreadySent) {
                return ['type' => 'duplicate'];
            }

            $timetable = app(TimetableProvider::class);

            foreach ($slots as $slot) {
                $date = $slot['reservation_date'];
                $start = $slot['start_time'];
                $end = $slot['end_time'];

                // 課表上這段時間有課：不能借（畫面本來就點不到，這裡擋自己送出的請求與開著舊頁面的情況）。
                $hasClass = collect($timetable->getDaySchedule($classroom, Carbon::parse($date)))
                    ->contains(fn (array $period) => ($period['is_class'] ?? false) && $start < $period['end_time'] && $end > $period['start_time']);
                if ($hasClass) {
                    return ['type' => 'class', 'date' => $date, 'start' => substr($start, 0, 5)];
                }

                // 和其他「已核准」的時段重疊就不能送出（包含部分核准申請裡已同意的時段）。
                $conflict = app(ReservationReviewService::class)->approvedConflict($classroom->id, $date, $start, $end);

                if ($conflict) {
                    return [
                        'type' => 'conflict',
                        'reservation' => $conflict,
                        'date' => $date,
                    ];
                }

            }


            $reservation = ClassroomReservation::create([
                'classroom_id' => $classroom->id,
                'requester_id' => $request->user()->id,
                'class_name' => $validated['class_name'],
                'major_id' => $validated['major_id'] ?? null,
                'class_grade' => ! empty($validated['major_id']) ? (int) $validated['class_grade'] : null,
                'class_section' => ! empty($validated['major_id']) ? (int) $validated['class_section'] : null,
                'status' => 'pending',
                'purpose' => $validated['purpose'] ?? null,
                'is_all_or_nothing' => (bool) ($validated['is_all_or_nothing'] ?? false),
            ]);

            foreach ($slots as $slot) {
                $reservation->slots()->create([
                    'reservation_date' => $slot['reservation_date'],
                    'start_time' => $slot['start_time'],
                    'end_time' => $slot['end_time'],
                    'period_number' => $slot['period_number'] ?? null,
                ]);
            }

            AuditLogger::log(
                'created',
                $reservation,
                [
                    'classroom_id' => $classroom->id,
                    'class_name' => $reservation->class_name,
                    'slots' => $slots,
                    'status' => $reservation->status,
                ],
                '建立空間申請：' . $reservation->class_name
            );

            return ['type' => 'created'];
        });

        if ($result['type'] === 'unavailable') {
            return back()
                ->withInput()
                ->with('error', '這間教室目前已停用，無法預約。');
        }

        if ($result['type'] === 'suspended') {
            return back()
                ->withInput()
                ->with('error', '這間教室的核心設備停用或維修中，目前暫停預約，無法送出申請。');
        }

        if ($result['type'] === 'duplicate') {
            return redirect()->route('reservations.index')->with('error', '相同班級與時段的申請已經送出、正在等待審核，這次沒有重複建立。');
        }

        if ($result['type'] === 'class') {
            return back()
                ->withInput()
                ->with('error', $result['date'] . ' ' . $result['start'] . ' 這個時段已經排課，請改選其他時間。');
        }

        if ($result['type'] === 'conflict') {
            $conflict = $result['reservation'];

            return back()
                ->withInput()
                ->with(
                    'error',
                    $result['date'] . ' 的這個時段已經核准給「' .
                    $conflict->class_name . '」（' .
                    substr((string) $conflict->start_time, 0, 5) . '-' .
                    substr((string) $conflict->end_time, 0, 5) .
                    '），請改選其他時間。'
                );
        }


        // 送出後一律回到「空間申請」主畫面（reservations.index），不停留在送出申請的畫面：
        // 有審核權限的人回到全部申請的列表，其他人回到有課表的申請頁（頁面最上面看得到成功訊息）。
        return redirect()
            ->route('reservations.index')
            ->with('success', $request->user()->hasPermission('reservations.manage')
                ? '已送出預約申請，請等待審核。可以在空間申請右上角的「我的申請」查看進度。'
                : '已送出預約申請，請等待審核。可以在下方「我的申請」查看進度。');
    }
    /**
     * 逐節審核：decisions[時段 id] = approved／rejected，每一節都要選；拒絕原因（選填）套用在被拒絕的節次。
     */
    public function review(Request $request, ClassroomReservation $reservation, ReservationReviewService $reviewService)
    {
        abort_unless($request->user()->hasPermission('reservations.manage'), 403);

        $validated = $request->validate([
            'decisions' => ['required', 'array'],
            'decisions.*' => ['required', 'in:approved,rejected'],
            'rejection_reason' => ['nullable', 'string', 'max:500'],
        ], [
            'decisions.required' => '請替每一節選擇同意或拒絕。',
            'decisions.*.in' => '每一節只能選同意或拒絕。',
            'rejection_reason.max' => '拒絕原因不可超過 500 個字元。',
        ]);

        return $this->afterReview($reviewService->review(
            $reservation,
            $request->user(),
            array_map('strval', $validated['decisions']),
            $validated['rejection_reason'] ?? null
        ));
    }

    /** 整筆同意（每個還沒審核的節次都同意）。 */
    public function approve(Request $request, ClassroomReservation $reservation, ReservationReviewService $reviewService)
    {
        abort_unless($request->user()->hasPermission('reservations.manage'), 403);

        return $this->afterReview($reviewService->approveAll($reservation, $request->user()));
    }

    /** 整筆拒絕（每個還沒審核的節次都拒絕）；拒絕原因選填。 */
    public function reject(Request $request, ClassroomReservation $reservation, ReservationReviewService $reviewService)
    {
        abort_unless($request->user()->hasPermission('reservations.manage'), 403);

        $validated = $request->validate([
            'rejection_reason' => ['nullable', 'string', 'max:500'],
        ], [
            'rejection_reason.max' => '拒絕原因不可超過 500 個字元。',
        ]);

        return $this->afterReview(
            $reviewService->rejectAll($reservation, $request->user(), $validated['rejection_reason'] ?? null)
        );
    }

    /**
     * 審核完成後回到空間申請列表並顯示訊息。
     * 從對話框（?modal=1）送出時，EmbeddedModal 會關掉對話框、讓列表頁重新整理。
     */
    private function afterReview(array $result)
    {
        $redirect = redirect()->route('reservations.index');

        return match ($result['type']) {
            'already_reviewed' => $redirect->with('error', '這筆預約已經審核過，無法重複操作。'),
            'incomplete' => back()->with('error', '請替每一節選擇同意或拒絕。'),
            'is_all_or_nothing' => back()->with('error', '申請人選了「其中一節無法借用就整筆不要」，只能全部同意或全部拒絕。'),
            'unavailable' => $redirect->with('error', '教室目前已停用，或核心設備停用或維修中而暫停預約，無法同意此預約（仍可拒絕）。'),
            'conflict' => ($result['whole_rejected'] ?? false)
                ? $redirect->with('error', '下列節次已核准給其他申請；這筆申請選了整筆，已自動整筆拒絕：' . implode('、', $result['slots']))
                : back()->with('error', '下列節次已核准給其他申請，不能同意，請改成拒絕：' . implode('、', $result['slots'])),
            default => $redirect->with('success', match ($result['status']) {
                ClassroomReservation::STATUS_APPROVED => '預約已核准。',
                ClassroomReservation::STATUS_PARTIALLY_APPROVED => '預約已部分核准。',
                ClassroomReservation::STATUS_REJECTED => '預約已拒絕。',
                default => '已儲存審核結果。',
            } . $this->autoRejectedMessage($result['auto_rejected_details'] ?? [])),
        };
    }

    /**
     * 核准後被自動拒絕的其他申請，逐筆列出：
     * 以下時段因重疊已自動拒絕：「A 班」整筆 3 節（2026-11-27 第 1 節、第 2 節、第 3 節）；「B 班」2026-11-27 第 3 節。
     *
     * @param  list<array{class_name: string, whole: bool, count: int, text: string}>  $details
     */
    private function autoRejectedMessage(array $details): string
    {
        if (! $details) {
            return '';
        }

        $parts = array_map(fn (array $d) => $d['whole']
            ? "「{$d['class_name']}」整筆 {$d['count']} 節（{$d['text']}）"
            : "「{$d['class_name']}」{$d['text']}", $details);

        return '以下時段因重疊已自動拒絕：' . implode('；', $parts) . '。';
    }
}
