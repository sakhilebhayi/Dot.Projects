<?php

namespace App\Livewire;

use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

class NotificationBell extends Component
{
    /** Set when the bell is first opened (dot-ui's `dot:menu-open`): until then a page carries only the unread count. */
    public bool $loaded = false;

    #[Computed]
    public function notifications(): Collection
    {
        return auth()->user()->notifications()->latest()->limit(10)->get();
    }

    #[Computed]
    public function unreadCount(): int
    {
        return auth()->user()->unreadNotifications()->count();
    }

    public function load(): void
    {
        $this->loaded = true;
    }

    public function markAsRead(string $notificationId): void
    {
        auth()->user()->notifications()->where('id', $notificationId)->first()?->markAsRead();
        unset($this->notifications, $this->unreadCount);
    }

    /** Marks a notice read and goes where it points, on this site only (EA-2, E-04). */
    public function open(string $notificationId): void
    {
        $notice = auth()->user()->notifications()->where('id', $notificationId)->first();
        if ($notice === null) {
            return;
        }
        $notice->markAsRead();
        unset($this->notifications, $this->unreadCount);
        $url = (string) ($notice->data['url'] ?? '');
        if (self::isOwnUrl($url)) {
            $this->redirect($url);
        }
    }

    public static function isOwnUrl(string $url): bool
    {
        if ($url === '' || str_starts_with($url, '//')) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return true;
        }
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && strcasecmp($host, (string) parse_url((string) config('app.url'), PHP_URL_HOST)) === 0;
    }

    /** Re-reads the count and list; a refresh never marks anything read (EA-2, E-04). */
    #[On('notifications-refresh')]
    public function refreshList(): void
    {
        unset($this->notifications, $this->unreadCount);
    }

    public function markAllAsRead(): void
    {
        auth()->user()->unreadNotifications->markAsRead();
        unset($this->notifications, $this->unreadCount);
    }

    public function render()
    {
        return view('livewire.notification-bell');
    }
}
