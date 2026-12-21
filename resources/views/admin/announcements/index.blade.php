@extends('layouts.admin')
@section('title', 'Announcements')
@section('content')
<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-slate-900">Announcements</h1>
            <p class="mt-1 text-sm text-slate-600">Manage homepage and member dashboard messages by date and audience.</p>
        </div>
        <a href="{{ route('admin.announcements.create') }}" class="rounded-xl bg-blue-600 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-700">Create announcement</a>
    </div>
    <div class="overflow-x-auto rounded-2xl border border-slate-200 bg-white">
        <table class="min-w-full divide-y divide-slate-100 text-left text-sm">
            <thead class="bg-slate-50 text-xs uppercase text-slate-500"><tr><th class="p-4">Title</th><th class="p-4">Audience</th><th class="p-4">Schedule</th><th class="p-4">Status</th><th class="p-4">Actions</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($announcements as $announcement)
                    <tr>
                        <td class="p-4 font-semibold text-slate-900">{{ $announcement->title }}</td>
                        <td class="p-4">{{ \App\Models\Announcement::AUDIENCES[$announcement->audience] ?? $announcement->audience }}</td>
                        <td class="p-4 text-slate-600">{{ $announcement->starts_at->format('d M Y H:i') }}<br>{{ $announcement->expires_at ? 'Until '.$announcement->expires_at->format('d M Y H:i') : 'No expiry' }}</td>
                        <td class="p-4">
                            @if(!$announcement->is_active) Draft
                            @elseif($announcement->starts_at->isFuture()) Scheduled
                            @elseif($announcement->expires_at && !$announcement->expires_at->isFuture()) Expired
                            @else Displaying
                            @endif
                        </td>
                        <td class="p-4"><div class="flex items-center gap-4">
                            <a href="{{ route('admin.announcements.edit', $announcement) }}" class="font-semibold text-blue-700 hover:underline">Edit</a>
                            <form action="{{ route('admin.announcements.destroy', $announcement) }}" method="POST" onsubmit="return confirm('Delete this announcement?')">@csrf @method('DELETE')<button class="font-semibold text-red-700 hover:underline">Delete</button></form>
                        </div></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="p-10 text-center text-slate-500">No announcements yet. Create a message and choose when customers should see it.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $announcements->links() }}
</div>
@endsection
