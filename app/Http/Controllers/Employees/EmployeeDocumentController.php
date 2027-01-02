<?php

namespace App\Http\Controllers\Employees;

use App\Http\Controllers\Controller;
use App\Http\Requests\EmployeeDocumentRequest;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Support\PayAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeDocumentController extends Controller
{
    public function store(EmployeeDocumentRequest $request, Employee $employee): RedirectResponse|JsonResponse
    {
        $this->authorize('view', $employee);
        abort_unless(PayAccess::canAddDocuments($request->user(), $employee), 403);
        $file = $request->file('document');
        $path = $file->store('employee-documents/'.$employee->id, 'local');

        EmployeeDocument::query()->create([
            'employee_id' => $employee->id,
            'title' => $request->string('title')->toString(),
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType(),
            'size' => $file->getSize(),
            'uploaded_by' => $request->user()->id,
        ]);

        if ($request->expectsJson()) {
            return $this->listResponse($employee, 'Document uploaded.');
        }

        return back()->with('success', 'Document uploaded.');
    }

    public function updateOwn(EmployeeDocumentRequest $request, EmployeeDocument $document): RedirectResponse
    {
        $changes = ['title' => $request->validated('title')];
        $oldPath = $document->file_path;
        $file = $request->file('document');
        if ($file) {
            $path = $file->store('employee-documents/'.$document->employee_id, 'local');
            abort_unless($path, 500);
            $changes += [
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime' => $file->getMimeType(),
                'size' => $file->getSize(),
                'uploaded_by' => $request->user()->id,
            ];
        }

        try {
            $document->update($changes);
        } catch (\Throwable $error) {
            if ($file) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }
        if ($file && $oldPath !== $path) {
            Storage::disk('local')->delete($oldPath);
        }

        return back()->with('success', 'Document updated.');
    }

    public function view(Employee $employee, EmployeeDocument $document): StreamedResponse|Response
    {
        $this->authorize('view', $employee);
        abort_unless((int) $document->employee_id === (int) $employee->id, 404);
        abort_unless(PayAccess::canViewDocuments(request()->user(), $employee), 403);
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);

        return Storage::disk('local')->response($document->file_path, $document->original_name, [
            'Content-Type' => $document->mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.$document->original_name.'"',
        ]);
    }

    public function download(Employee $employee, EmployeeDocument $document): StreamedResponse
    {
        $this->authorize('view', $employee);
        abort_unless((int) $document->employee_id === (int) $employee->id, 404);
        abort_unless(PayAccess::canViewDocuments(request()->user(), $employee), 403);
        abort_unless(Storage::disk('local')->exists($document->file_path), 404);

        return Storage::disk('local')->download($document->file_path, $document->original_name);
    }

    public function destroy(Employee $employee, EmployeeDocument $document): RedirectResponse|JsonResponse
    {
        $this->authorize('view', $employee);
        abort_unless(PayAccess::canDeleteDocuments(request()->user(), $employee), 403);
        abort_unless((int) $document->employee_id === (int) $employee->id, 404);
        Storage::disk('local')->delete($document->file_path);
        $document->delete();

        if (request()->expectsJson()) {
            return $this->listResponse($employee, 'Document deleted.');
        }

        return back()->with('success', 'Document deleted.');
    }

    private function listResponse(Employee $employee, string $message): JsonResponse
    {
        $user = request()->user();
        $documents = $employee->documents()->get();

        return response()->json([
            'message' => __($message),
            'count' => $documents->count(),
            'html' => view('employees._form-documents', [
                'employee' => $employee,
                'documents' => $documents,
                'canViewDocuments' => PayAccess::canViewDocuments($user, $employee),
                'canDeleteDocuments' => PayAccess::canDeleteDocuments($user, $employee),
            ])->render(),
        ]);
    }
}
