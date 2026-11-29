{{-- 自助排除知識庫列表頁（對應 KnowledgeBaseController::index）：所有登入者都能看；新增／編輯／刪除按鈕只有 knowledge-base.manage 權限者看得到。 --}}
{{-- （Blade 的基本觀念見 layouts/app.blade.php 檔頭。） --}}
{{-- 套用主版面（導覽列、側邊選單都由它提供）。 --}}
@extends('layouts.app')

@section('title', __('knowledge_base.index_title'))

{{-- 從這裡開始是「放進主版面中間」的內容，到 @endsection 結束。 --}}
@section('content')
<div class="tb">
    <div class="tb-header">
        <div>
            <h1 class="tb-title">{{ __('knowledge_base.index_heading') }}</h1>
        </div>
        {{-- @can：有「管理知識庫」權限才顯示「新增」按鈕。 --}}
        @can('knowledge-base.manage')
            <a class="tb-btn tb-btn-primary" href="{{ route('knowledge-base.create') }}" data-modal-frame data-modal-title="{{ __('knowledge_base.add_entry') }}" data-modal-size="xl">
                <i class="bi bi-plus-lg"></i>{{ __('knowledge_base.add_entry') }}
            </a>
        @endcan
    </div>

    {{-- 搜尋：跟空間申請一樣只有一個輸入框，輸入任何一段文字（標題、分類、故障現象、排除步驟）都找得到；
         搜尋框和按鈕不論寬窄都在同一行。（網址上的 ?category= 仍然有效，例如別頁連過來只看某一類。） --}}
    @php
        $searching = $keyword !== '' || $category !== '';
    @endphp
    <form method="GET" action="{{ route('knowledge-base.index') }}" class="tb-form-row tb-form-row-nowrap" role="search">
        @if ($category !== '')
            <input type="hidden" name="category" value="{{ $category }}">
        @endif
        <label for="kb-keyword" class="visually-hidden">搜尋（標題／分類／故障現象／排除步驟）</label>
        <input type="text" id="kb-keyword" name="keyword" class="tb-input tb-input-pill" style="flex: 1 1 0; min-width: 0"
            value="{{ $keyword }}" placeholder="搜尋標題、分類、故障現象或排除步驟，例如 投影機、沒有畫面、網路">
        <button type="submit" class="tb-btn tb-btn-dark">搜尋</button>
        @if ($searching)
            <a href="{{ route('knowledge-base.index') }}" class="tb-btn tb-btn-outline">清除</a>
        @endif
    </form>
    @if ($searching)
        <div class="small text-muted">
            @if ($category !== '')分類：{{ $category }}・@endif{{ __('knowledge_base.search.result_count', ['count' => $knowledgeBaseEntries->total()]) }}
        </div>
    @endif

    {{-- 沒有任何文章時顯示提示；否則顯示表格。 --}}
    @if ($knowledgeBaseEntries->isEmpty())
        <div class="tb-card tb-empty">{{ $searching ? __('knowledge_base.search.no_results') : __('knowledge_base.empty_list') }}</div>
    @else
        <section class="tb-table-wrap" data-no-fit>
            <div class="table-responsive">
                {{-- 資料表格（有框線）。 --}}
                <table class="tb-table tb-table-hover">
                    <thead>
                        <tr>
                            <th>{{ __('knowledge_base.table.title') }}</th>
                            <th>{{ __('knowledge_base.table.category') }}</th>
                            {{-- 上架狀態與操作欄只給有管理權限的人：一般使用者看到的文章一定都是已上架，操作欄也沒有任何按鈕，整欄不顯示。 --}}
                            @can('knowledge-base.manage')
                                <th class="text-center">{{ __('knowledge_base.table.status') }}</th>
                            @endcan
                            <th>{{ __('knowledge_base.table.updated_at') }}</th>
                            {{-- 查看次數：打開文章一次加 1，列表依這個數字由多到少排；所有人都看得到。 --}}
                            <th class="text-end text-nowrap">查看次數</th>
                            @can('knowledge-base.manage')
                                <th class="text-end tb-col-fit">{{ __('knowledge_base.table.actions') }}</th>
                            @endcan
                        </tr>
                    </thead>
                    <tbody>
                        {{-- 逐一列出每篇文章。 --}}
                        @foreach ($knowledgeBaseEntries as $entry)
                            {{-- 點這一列的任何地方都會在畫面中的對話框打開文章（data-modal-frame-href，行為在共用版型）。 --}}
                            <tr data-modal-frame-href="{{ route('knowledge-base.show', $entry) }}" data-modal-title="知識庫文章" data-modal-size="xl" tabindex="0" role="link">
                                <td class="fw-semibold">{{ $entry->title }}</td>
                                <td>{{ $entry->category ?? __('knowledge_base.uncategorized') }}</td>
                                @can('knowledge-base.manage')
                                <td class="text-center">
                                    {{-- 上架狀態徽章：綠色「已上架」或灰色「未上架」。 --}}
                                    @if ($entry->is_published)
                                        <span class="badge tb-pill tb-pill-ok">{{ __('knowledge_base.published') }}</span>
                                    @else
                                        <span class="badge tb-pill tb-pill-muted">{{ __('knowledge_base.unpublished') }}</span>
                                    @endif
                                </td>
                                @endcan
                                {{-- 最後更新時間，格式化成「年-月-日 時:分」。 --}}
                                <td>{{ $entry->updated_at->format('Y-m-d H:i') }}</td>
                                <td class="text-end tb-num">
                                    {{-- 查看次數：灰色、不能按的膠囊（眼睛圖示＋次數）。 --}}
                                    <span class="tb-view-count" title="查看次數" data-onion-keep><i class="bi bi-eye" aria-hidden="true"></i>{{ number_format($entry->view_count) }}</span>
                                </td>
                                @can('knowledge-base.manage')
                                <td class="text-end tb-col-fit">
                                    <div class="d-inline-flex gap-1">
                                        {{-- 閱讀文章：點這一列在對話框打開（不另外放「查看」按鈕）。 --}}
                                        @can('knowledge-base.manage')
                                            <a class="btn btn-outline-primary btn-sm icon-btn" href="{{ route('knowledge-base.edit', $entry) }}" data-modal-frame data-modal-title="修改文章" data-modal-size="lg"
                                                title="{{ __('common.buttons.edit') }}" aria-label="{{ __('common.buttons.edit') }}"><i class="bi bi-pencil"></i></a>
                                            {{-- 刪除按鈕（垃圾桶圖示）：只有管理權限者看得到，送出前先確認。 --}}
                                            <form method="POST" action="{{ route('knowledge-base.destroy', $entry) }}"
                                                data-confirm="{{ __('knowledge_base.confirm_delete', ['title' => $entry->title]) }}">
                                                @csrf
                                                {{-- 用隱藏欄位把 POST 偽裝成 DELETE。 --}}
                                                @method('DELETE')
                                                <button class="btn btn-outline-danger btn-sm icon-btn" type="submit"
                                                    title="{{ __('common.buttons.delete') }}" aria-label="{{ __('common.buttons.delete') }}"><i class="bi bi-trash"></i></button>
                                            </form>
                                        @endcan
                                    </div>
                                </td>
                                @endcan
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <div>
            {{-- 分頁按鈕。 --}}
            @include('layouts.pager', ['paginator' => $knowledgeBaseEntries])
        </div>
    @endif
</div>
@endsection
