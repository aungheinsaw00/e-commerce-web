<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AnnouncementRequest;
use App\Models\Announcement;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

class AnnouncementController extends Controller
{
    use AuthorizesRequests;

    public function index()
    {
        $this->authorize('viewAny', Announcement::class);
        $announcements = Announcement::orderByDesc('starts_at')->orderByDesc('id')->paginate(20);

        return view('admin.announcements.index', compact('announcements'));
    }

    public function create()
    {
        $this->authorize('create', Announcement::class);

        return view('admin.announcements.create', ['announcement' => new Announcement(['audience' => 'all', 'starts_at' => now(), 'is_active' => false])]);
    }

    public function store(AnnouncementRequest $request)
    {
        $this->authorize('create', Announcement::class);
        Announcement::create($request->validated() + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);

        return redirect()->route('admin.announcements.index')->with('success', 'Announcement created. Its schedule and audience control when it appears.');
    }

    public function edit(Announcement $announcement)
    {
        $this->authorize('update', $announcement);

        return view('admin.announcements.edit', compact('announcement'));
    }

    public function update(AnnouncementRequest $request, Announcement $announcement)
    {
        $this->authorize('update', $announcement);
        $announcement->update($request->validated() + ['updated_by' => $request->user()->id]);

        return redirect()->route('admin.announcements.index')->with('success', 'Announcement updated.');
    }

    public function destroy(Announcement $announcement)
    {
        $this->authorize('delete', $announcement);
        $announcement->delete();

        return redirect()->route('admin.announcements.index')->with('success', 'Announcement deleted.');
    }
}
