<?php

declare(strict_types=1);

namespace App\Support\CrmInbox;

use App\Support\Filament\DepartmentNavigationPermissionRegistry;
use App\Support\Filament\UserNavigationAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Analistas del mismo departamento que pueden abrir la bandeja: SUPERADMIN o con el permiso
 * «Atención WhatsApp» del panel. Pasar o asignar un caso a alguien sin acceso lo dejaría varado.
 * En un área compartida («Información general») vale cualquiera de las tres bandejas, siempre que
 * el departamento y el permiso sean del mismo módulo.
 * La lista se arma al abrir el control, no en cada refresco.
 */
final class CrmInboxColleagues
{
    /**
     * @return list<array{id: int, name: string}>
     */
    public static function forArea(?string $area, ?int $exceptUserId = null): array
    {
        if (! Schema::hasTable('users')) {
            return [];
        }

        $colleagues = [];

        $permitted = self::permittedByDepartment($area);

        $rows = DB::table('users')
            ->where('status', 'ACTIVO')
            ->where('email', 'like', '%@tudrencasa.com')
            ->orderBy('name')
            ->get(['id', 'name', 'departament']);

        foreach ($rows as $row) {
            $id = (int) $row->id;

            if ($exceptUserId !== null && $id === $exceptUserId) {
                continue;
            }

            $departments = self::departmentsOf($row->departament);

            if (! self::attends($id, $departments, $permitted)) {
                continue;
            }

            $name = trim((string) $row->name);
            $colleagues[] = [
                'id' => $id,
                'name' => $name !== '' ? $name : 'Analista',
            ];

            if (count($colleagues) >= 40) {
                break;
            }
        }

        return $colleagues;
    }

    public static function nameInArea(?string $area, int $userId): ?string
    {
        foreach (self::forArea($area) as $colleague) {
            if ($colleague['id'] === $userId) {
                return $colleague['name'];
            }
        }

        return null;
    }

    /**
     * Por cada departamento que atiende el área, quién tiene el permiso de su bandeja (id => true),
     * sin contar a los SUPERADMIN, que entran siempre. Null en un departamento cuya página no exige permiso.
     *
     * @return array<string, array<int, true>|null>
     */
    public static function permittedByDepartment(?string $area): array
    {
        $result = [];

        foreach (CrmInboxAreas::panelsFor($area) as $panel) {
            $result[CrmInboxAreas::departmentOfPanel($panel)] = self::permittedForPanel($panel);
        }

        return $result;
    }

    /**
     * ¿Atiende el área? Tiene el departamento de alguna de sus bandejas y, en ese mismo módulo,
     * el permiso (o es SUPERADMIN).
     *
     * @param  list<string>  $departments
     * @param  array<string, array<int, true>|null>  $permitted
     */
    public static function attends(int $userId, array $departments, array $permitted): bool
    {
        $superAdmin = in_array('SUPERADMIN', $departments, true);

        foreach ($permitted as $department => $ids) {
            if (! in_array($department, $departments, true)) {
                continue;
            }

            if ($ids === null || $superAdmin || isset($ids[$userId])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Usuarios con el permiso de la bandeja del panel (id => true). Null si la página no exige permiso.
     *
     * @return array<int, true>|null
     */
    private static function permittedForPanel(string $panel): ?array
    {
        $department = CrmInboxAreas::departmentOfPanel($panel);
        $page = CrmIncomingAlerts::inboxPage($panel);
        $slugs = $page !== null ? DepartmentNavigationPermissionRegistry::slugsFor($page) : [];

        if ($slugs === []) {
            return null;
        }

        if (! Schema::hasTable('user_permissions') || ! Schema::hasTable('permissions')) {
            return [];
        }

        return DB::table('user_permissions')
            ->join('permissions', 'permissions.id', '=', 'user_permissions.permission_id')
            ->where('permissions.module', $department)
            ->whereIn('permissions.slug', UserNavigationAccess::expandPermissionSlugs($slugs))
            ->distinct()
            ->pluck('user_permissions.user_id')
            ->mapWithKeys(fn (mixed $id): array => [(int) $id => true])
            ->all();
    }

    /**
     * @return list<string>
     */
    public static function departmentsOf(mixed $raw): array
    {
        if (is_array($raw)) {
            $decoded = $raw;
        } else {
            $decoded = json_decode((string) $raw, true);
        }

        if (! is_array($decoded)) {
            return [];
        }

        $departments = [];

        foreach ($decoded as $item) {
            if (is_string($item) && trim($item) !== '') {
                $departments[] = strtoupper(trim($item));
            }
        }

        return $departments;
    }
}
