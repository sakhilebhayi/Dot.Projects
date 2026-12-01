<x-app-layout>
    <x-slot name="title">Notifications</x-slot>
    <x-slot name="header"><b>Notifications</b></x-slot>
    @php($unread = $notifications->getCollection()->whereNull('read_at')->count())
    <div class="pg-page pg-page--narrow">
        <div class="pg-titlerow">
            <div>
                <h1 class="pg-title">Notifications</h1>
                <p class="pg-finding">{{ $notifications->total() ? ($unread ? $unread.' unread on this page. ' : 'All read. ') : '' }}Milestones coming due, comments on your projects and tasks given to you.</p>
            </div>
            @if ($unread)
                <form method="POST" action="{{ route('notifications.read-all') }}">
                    @csrf
                    <button type="submit" class="pg-btn pg-btn--secondary">Mark all read</button>
                </form>
            @endif
        </div>
        @if (session('status'))<p class="pg-help" role="status">{{ session('status') }}</p>@endif
        <div class="pg-card">
            @forelse ($notifications as $notification)
                <a href="{{ \App\Livewire\NotificationBell::isOwnUrl((string) ($notification->data['url'] ?? '')) ? $notification->data['url'] : route('dashboard') }}" class="pg-row pg-notif-row">
                    <div>
                        <span class="{{ $notification->read_at ? 'pg-notif-read' : 'pg-notif-unread' }}">{{ $notification->data['title'] ?? 'Notification' }}</span>
                        <div class="pg-sub">{{ $notification->data['message'] ?? '' }}</div>
                    </div>
                    <span class="pg-sub pg-notif-when">
                        <time datetime="{{ $notification->created_at->toIso8601String() }}">{{ $notification->created_at->diffForHumans() }}</time>
                        @unless ($notification->read_at)<span class="pg-pill pg-notif-pill">Unread</span>@endunless
                    </span>
                </a>
            @empty
                <p class="pg-empty">Nothing yet. Milestone reminders, comments on your projects and tasks given to you appear here.</p>
            @endforelse
        </div>
        @if ($notifications->hasPages())<div class="pg-notif-pages">{{ $notifications->links() }}</div>@endif
    </div>
</x-app-layout>
