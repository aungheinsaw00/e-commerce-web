@extends('layouts.admin')
@section('title', 'Edit Announcement')
@section('content')
<div class="mx-auto max-w-3xl space-y-6">
    <h1 class="text-2xl font-bold text-slate-900">Edit announcement</h1>
    <form action="{{ route('admin.announcements.update', $announcement) }}" method="POST" class="space-y-6 rounded-2xl border border-blue-100 bg-white p-6">
        @csrf @method('PUT')
        @include('admin.announcements.form')
        <button class="rounded-xl bg-blue-600 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-700">Save announcement</button>
        <a href="{{ route('admin.announcements.index') }}" class="ml-4 text-sm font-semibold text-slate-600">Cancel</a>
    </form>
</div>
@endsection
