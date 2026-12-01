{{-- 報修單取消通知信的內容（Markdown 郵件版面，由 App\Mail\RepairCancelledMail 使用）。 --}}
<x-mail::message>
# {{ __('mail.cancelled.heading') }}

{{ \App\Support\MailText::line(__('mail.cancelled.intro', ['title' => $repairRequest->title])) }}

**{{ __('mail.cancelled.description_heading') }}**
{{ \App\Support\MailText::block($repairRequest->displayDescription()) }}

<x-mail::button :url="\App\Support\SiteUrl::to(route('repairs.show', $repairRequest, false))">
{{ __('mail.cancelled.view_button') }}
</x-mail::button>

{{ __('mail.cancelled.footer') }}<br>
{{ config('app.name') }}
</x-mail::message>
