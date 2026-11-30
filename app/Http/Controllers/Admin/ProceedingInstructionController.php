<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Master\Models\ProceedingInstruction;
use App\Domain\Master\Requests\ProceedingInstructionRequest;
use App\Domain\Master\Services\MasterCrudService;
use App\Enums\MasterStatus;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * The CGPSC Admin's master of the instructions offered on Generate Proceeding (MoM of
 * 27 November 2026, point 12). The admin group's role gate is the authorization.
 */
class ProceedingInstructionController extends Controller
{
    public function __construct(private readonly MasterCrudService $crud) {}

    public function index(): View
    {
        return view('admin.proceeding-instructions.index', [
            'instructions' => ProceedingInstruction::query()->orderBy('sort_order')->orderBy('id')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.proceeding-instructions.form', ['instruction' => new ProceedingInstruction(['status' => MasterStatus::Active->value]), 'statuses' => MasterStatus::cases()]);
    }

    public function store(ProceedingInstructionRequest $request): RedirectResponse
    {
        $this->crud->create(new ProceedingInstruction, $request->validated());

        return redirect()->route('admin.proceeding-instructions.index')->with('status', __('admin.proceeding_instructions.created'));
    }

    public function edit(ProceedingInstruction $proceedingInstruction): View
    {
        return view('admin.proceeding-instructions.form', ['instruction' => $proceedingInstruction, 'statuses' => MasterStatus::cases()]);
    }

    public function update(ProceedingInstructionRequest $request, ProceedingInstruction $proceedingInstruction): RedirectResponse
    {
        $this->crud->update($proceedingInstruction, $request->validated());

        return redirect()->route('admin.proceeding-instructions.index')->with('status', __('admin.proceeding_instructions.updated'));
    }

    public function destroy(ProceedingInstruction $proceedingInstruction): RedirectResponse
    {
        $this->crud->delete($proceedingInstruction);

        return redirect()->route('admin.proceeding-instructions.index')->with('status', __('admin.proceeding_instructions.deleted'));
    }
}
