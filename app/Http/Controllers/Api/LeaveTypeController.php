<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\LeaveTypeResource;
use App\Models\LeaveType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LeaveTypeController extends Controller
{
    public function index(Request $request)
    {
        $values = $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        return LeaveTypeResource::collection(LeaveType::query()->orderBy('name')->paginate($values['per_page'] ?? 10));
    }

    public function store(Request $request): LeaveTypeResource
    {
        return new LeaveTypeResource(LeaveType::create($this->validated($request))->refresh());
    }

    public function show(LeaveType $leaveType): LeaveTypeResource
    {
        return new LeaveTypeResource($leaveType);
    }

    public function update(Request $request, LeaveType $leaveType): LeaveTypeResource
    {
        $leaveType->update($this->validated($request, $leaveType));

        return new LeaveTypeResource($leaveType);
    }

    public function destroy(LeaveType $leaveType)
    {
        $leaveType->update(['active' => false]);

        return response()->noContent();
    }

    public function holidays(): array
    {
        return ['data' => DB::table('leave_holidays')->orderBy('date')->get()];
    }

    public function storeHoliday(Request $request)
    {
        $holiday = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'unique:leave_holidays,date'],
            'name' => ['required', 'string', 'max:255'],
        ]);
        $id = DB::table('leave_holidays')->insertGetId($holiday);

        return response()->json(['data' => [...$holiday, 'id' => $id]], 201);
    }

    public function destroyHoliday(int $holiday)
    {
        abort_unless(DB::table('leave_holidays')->where('id', $holiday)->delete(), 404);

        return response()->noContent();
    }

    private function validated(Request $request, ?LeaveType $type = null): array
    {
        $nameRule = Rule::unique('leave_types', 'name');
        if ($type !== null) {
            $nameRule->ignore($type);
        }

        return $request->validate([
            'name' => [...($type === null ? [] : ['sometimes']), 'required', 'string', 'max:255', $nameRule],
            'annual_days' => ['nullable', 'integer', 'between:0,366'],
            'active' => ['sometimes', 'boolean'],
        ]);
    }
}
