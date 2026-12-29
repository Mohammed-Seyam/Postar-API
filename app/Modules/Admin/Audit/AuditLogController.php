<?php

namespace App\Modules\Admin\Audit;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'action' => 'nullable|string|max:80',
            'admin_id' => 'nullable|integer',
            'target_type' => 'nullable|string|max:60',
            'target_id' => 'nullable|string|max:64',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        $query = AdminAuditLog::with('admin:id,name,email')->orderByDesc('id');

        foreach (['action', 'admin_id', 'target_type', 'target_id'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }

        if (isset($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }

        return response()->json($query->paginate($filters['per_page'] ?? 25));
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(AdminAuditLog::with('admin:id,name,email')->findOrFail($id));
    }
}
