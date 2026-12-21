<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\FacebookCatalogueArchiveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CatalogueImportController extends Controller
{
    public function create()
    {
        Gate::authorize('create', Product::class);

        return view('admin.catalogue-imports.create');
    }

    public function store(Request $request, FacebookCatalogueArchiveService $archives)
    {
        Gate::authorize('create', Product::class);
        $data = $request->validate([
            'action' => ['required', 'in:preview,apply'],
            'archive' => ['required_if:action,preview', 'file', 'max:51200', 'mimes:zip'],
            'ticket' => ['required_if:action,apply', 'uuid'],
        ]);
        $disk = Storage::disk('private');
        if ($data['action'] === 'preview') {
            $token = (string) Str::uuid();
            $path = $request->file('archive')->storeAs('imports', $token.'.zip', 'private');
            abort_unless($path, 500, 'The private archive could not be saved.');
            try {
                $result = $archives->run($disk->path($path));
            } catch (\Throwable $exception) {
                $disk->delete($path);

                return $this->failure($exception);
            }
            $previous = $request->session()->get('catalogue_import');
            if ($previous && is_string($previous['path'] ?? null)) {
                $disk->delete($previous['path']);
            }
            $request->session()->put('catalogue_import', [
                'ticket' => $token, 'path' => $path, 'user_id' => $request->user()->id,
                'sha256' => hash_file('sha256', $disk->path($path)), 'expires_at' => now()->addHour()->timestamp,
            ]);

            return view('admin.catalogue-imports.create', compact('result', 'token'));
        }
        $pending = $request->session()->get('catalogue_import');
        if (! $pending || ($pending['user_id'] ?? null) !== $request->user()->id
            || ($pending['ticket'] ?? null) !== $data['ticket'] || ($pending['expires_at'] ?? 0) <= now()->timestamp
            || ($pending['path'] ?? null) !== 'imports/'.$data['ticket'].'.zip'
            || ! $disk->exists($pending['path'])
            || ! hash_equals($pending['sha256'], hash_file('sha256', $disk->path($pending['path'])))) {
            throw ValidationException::withMessages(['archive' => 'The preview expired or changed. Upload the ZIP again before applying.']);
        }
        try {
            $result = $archives->run($disk->path($pending['path']), true);
        } catch (\Throwable $exception) {
            return $this->failure($exception);
        }
        $request->session()->forget('catalogue_import');

        // Retain the source privately for audit and future imports; it is never web-served.
        return view('admin.catalogue-imports.create', ['result' => $result, 'applied' => true]);
    }

    private function failure(\Throwable $exception)
    {
        if ($exception instanceof ValidationException) {
            throw $exception;
        }
        report($exception);
        throw ValidationException::withMessages(['archive' => $exception instanceof \RuntimeException ? $exception->getMessage() : 'The import failed and was rolled back. Check the application log.']);
    }
}
