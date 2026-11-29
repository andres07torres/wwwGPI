<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\AuditLog;
use App\Entity\Permission;
use App\Entity\Role;
use App\Entity\Tenant;
use App\Entity\User;
use App\Repository\AuditLogRepository;
use App\Repository\PermissionRepository;
use App\Repository\RoleRepository;
use App\Repository\TenantRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

#[Route('/admin')]
final class AdminController extends AbstractController
{
    /**
     * Vista principal del submódulo de Organizaciones (Tenants).
     */
    #[Route('/organizations', name: 'app_admin_organization_index', methods: ['GET'])]
    public function organizationIndex(
        TenantRepository $tenantRepository,
        UserRepository $userRepository,
    ): Response {
        /** @var User|null $currentUser */
        $currentUser = $this->getUser();
        if (!$currentUser) {
            return $this->redirectToRoute('app_login');
        }

        $tenants = $tenantRepository->findBy([], ['name' => 'ASC']);

        $totalTenants = count($tenants);
        $activeTenants = count(array_filter($tenants, fn(Tenant $t) => $t->isStatus()));
        $inactiveTenants = $totalTenants - $activeTenants;
        $totalUsersCount = $userRepository->count([]);

        return $this->render('admin/organization/index.html.twig', [
            'tenants' => $tenants,
            'currentTenantId' => $currentUser->getTenant()?->getId()?->toRfc4122(),
            'stats' => [
                'totalTenants' => $totalTenants,
                'activeTenants' => $activeTenants,
                'inactiveTenants' => $inactiveTenants,
                'totalUsersCount' => $totalUsersCount,
            ],
        ]);
    }

    /**
     * Consulta AJAX de los detalles completos de una organización.
     */
    #[Route('/organizations/{id}/detail', name: 'app_admin_organization_detail', methods: ['GET'])]
    public function organizationDetail(
        string $id,
        TenantRepository $tenantRepository,
    ): JsonResponse {
        try {
            $uuid = Uuid::fromString($id);
            $tenant = $tenantRepository->find($uuid);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['success' => false, 'message' => 'Identificador de organización inválido.'], Response::HTTP_BAD_REQUEST);
        }

        if (!$tenant) {
            return new JsonResponse(['success' => false, 'message' => 'Organización no encontrada.'], Response::HTTP_NOT_FOUND);
        }

        $users = [];
        foreach ($tenant->getUsers() as $user) {
            $users[] = [
                'id' => (string) $user->getId(),
                'name' => $user->getName() ?? $user->getUserIdentifier(),
                'email' => $user->getEmail(),
                'isActive' => $user->isStatus(),
            ];
        }

        return new JsonResponse([
            'success' => true,
            'organization' => [
                'id' => (string) $tenant->getId(),
                'name' => $tenant->getName(),
                'domain' => $tenant->getDomain(),
                'status' => $tenant->isStatus(),
                'createdAt' => $tenant->getCreatedAt()->format('d/m/Y H:i'),
                'updatedAt' => $tenant->getUpdatedAt()->format('d/m/Y H:i'),
                'usersCount' => $tenant->getUsers()->count(),
                'rolesCount' => $tenant->getRoles()->count(),
                'users' => $users,
            ],
        ]);
    }

    /**
     * Registrar una nueva organización.
     */
    #[Route('/organizations/create', name: 'app_admin_organization_create', methods: ['POST'])]
    public function organizationCreate(
        Request $request,
        TenantRepository $tenantRepository,
        EntityManagerInterface $em,
        CsrfTokenManagerInterface $csrfManager,
    ): Response {
        /** @var User|null $currentUser */
        $currentUser = $this->getUser();
        if (!$currentUser) {
            return $this->redirectToRoute('app_login');
        }

        $token = (string) $request->request->get('_csrf_token');
        if (!$csrfManager->isTokenValid(new CsrfToken('create_organization', $token))) {
            return $this->handleResponse($request, false, 'Token de seguridad inválido.', redirectRoute: 'app_admin_organization_index');
        }

        $name = trim((string) $request->request->get('name'));
        $domain = mb_strtolower(trim((string) $request->request->get('domain')));
        $status = $request->request->getBoolean('status', true);

        if ($name === '' || $domain === '') {
            return $this->handleResponse($request, false, 'El nombre y el dominio corporativo son campos obligatorios.', redirectRoute: 'app_admin_organization_index');
        }

        // Sanitización de dominio: remover espacios o protocolos accidentales
        $domain = preg_replace('/^https?:\/\//i', '', $domain) ?? $domain;
        $domain = trim($domain, '/');

        // Validar unicidad del dominio
        if ($tenantRepository->findOneBy(['domain' => $domain])) {
            return $this->handleResponse($request, false, sprintf('Ya existe una organización registrada con el dominio "%s".', $domain), redirectRoute: 'app_admin_organization_index');
        }

        $tenant = new Tenant();
        $tenant->setName($name);
        $tenant->setDomain($domain);
        $tenant->setStatus($status);

        $em->persist($tenant);
        $em->flush();

        // Registro de Auditoría
        $audit = new AuditLog();
        $audit->setTenant($tenant);
        $audit->setUser($currentUser);
        $audit->setAction('CREATE_ORGANIZATION');
        $audit->setEntityType('Tenant');
        $audit->setEntityId($tenant->getId());
        $audit->setNewValues([
            'name' => $name,
            'domain' => $domain,
            'status' => $status,
        ]);
        $em->persist($audit);
        $em->flush();

        return $this->handleResponse($request, true, sprintf('Organización "%s" registrada exitosamente.', $name), redirectRoute: 'app_admin_organization_index');
    }

    /**
     * Editar una organización existente.
     */
    #[Route('/organizations/{id}/edit', name: 'app_admin_organization_edit', methods: ['POST'])]
    public function organizationEdit(
        string $id,
        Request $request,
        TenantRepository $tenantRepository,
        EntityManagerInterface $em,
        CsrfTokenManagerInterface $csrfManager,
    ): Response {
        /** @var User|null $currentUser */
        $currentUser = $this->getUser();
        if (!$currentUser) {
            return $this->redirectToRoute('app_login');
        }

        try {
            $uuid = Uuid::fromString($id);
            $tenant = $tenantRepository->find($uuid);
        } catch (\InvalidArgumentException) {
            return $this->handleResponse($request, false, 'Identificador de organización inválido.', redirectRoute: 'app_admin_organization_index');
        }

        if (!$tenant) {
            return $this->handleResponse($request, false, 'La organización no existe o ya fue eliminada.', redirectRoute: 'app_admin_organization_index');
        }

        $token = (string) $request->request->get('_csrf_token');
        if (!$csrfManager->isTokenValid(new CsrfToken('edit_organization_' . $id, $token))) {
            return $this->handleResponse($request, false, 'Token de seguridad inválido.', redirectRoute: 'app_admin_organization_index');
        }

        $name = trim((string) $request->request->get('name'));
        $domain = mb_strtolower(trim((string) $request->request->get('domain')));
        $status = $request->request->getBoolean('status');

        if ($name === '' || $domain === '') {
            return $this->handleResponse($request, false, 'El nombre y el dominio corporativo son requeridos.', redirectRoute: 'app_admin_organization_index');
        }

        $domain = preg_replace('/^https?:\/\//i', '', $domain) ?? $domain;
        $domain = trim($domain, '/');

        // Validar unicidad del dominio contra otras organizaciones
        $existing = $tenantRepository->findOneBy(['domain' => $domain]);
        if ($existing && $tenant->getId() && !$existing->getId()?->equals($tenant->getId())) {
            return $this->handleResponse($request, false, sprintf('El dominio "%s" ya pertenece a otra organización registrada.', $domain), redirectRoute: 'app_admin_organization_index');
        }

        $oldValues = [
            'name' => $tenant->getName(),
            'domain' => $tenant->getDomain(),
            'status' => $tenant->isStatus(),
        ];

        $tenant->setName($name);
        $tenant->setDomain($domain);
        $tenant->setStatus($status);

        $em->flush();

        // Auditoría
        $audit = new AuditLog();
        $audit->setTenant($tenant);
        $audit->setUser($currentUser);
        $audit->setAction('UPDATE_ORGANIZATION');
        $audit->setEntityType('Tenant');
        $audit->setEntityId($tenant->getId());
        $audit->setOldValues($oldValues);
        $audit->setNewValues([
            'name' => $name,
            'domain' => $domain,
            'status' => $status,
        ]);
        $em->persist($audit);
        $em->flush();

        return $this->handleResponse($request, true, sprintf('Organización "%s" actualizada correctamente.', $name), redirectRoute: 'app_admin_organization_index');
    }

    /**
     * Alternar estado Activo / Inactivo de una organización.
     */
    #[Route('/organizations/{id}/toggle-status', name: 'app_admin_organization_toggle_status', methods: ['POST'])]
    public function organizationToggleStatus(
        string $id,
        Request $request,
        TenantRepository $tenantRepository,
        EntityManagerInterface $em,
        CsrfTokenManagerInterface $csrfManager,
    ): Response {
        /** @var User|null $currentUser */
        $currentUser = $this->getUser();
        if (!$currentUser) {
            return $this->redirectToRoute('app_login');
        }

        try {
            $uuid = Uuid::fromString($id);
            $tenant = $tenantRepository->find($uuid);
        } catch (\InvalidArgumentException) {
            return $this->handleResponse($request, false, 'Identificador de organización inválido.', redirectRoute: 'app_admin_organization_index');
        }

        if (!$tenant) {
            return $this->handleResponse($request, false, 'La organización no existe.', redirectRoute: 'app_admin_organization_index');
        }

        $token = (string) $request->request->get('_csrf_token');
        if (!$csrfManager->isTokenValid(new CsrfToken('toggle_organization_' . $id, $token))) {
            return $this->handleResponse($request, false, 'Token de seguridad inválido.', redirectRoute: 'app_admin_organization_index');
        }

        // Impedir que un usuario desactive su propia organización actual
        if ($currentUser->getTenant()?->getId()?->equals($tenant->getId()) && $tenant->isStatus()) {
            return $this->handleResponse($request, false, 'No puede desactivar la organización a la que pertenece su cuenta activa.', redirectRoute: 'app_admin_organization_index');
        }

        $newStatus = !$tenant->isStatus();
        $tenant->setStatus($newStatus);
        $em->flush();

        $audit = new AuditLog();
        $audit->setTenant($tenant);
        $audit->setUser($currentUser);
        $audit->setAction('TOGGLE_STATUS_ORGANIZATION');
        $audit->setEntityType('Tenant');
        $audit->setEntityId($tenant->getId());
        $audit->setNewValues(['status' => $newStatus]);
        $em->persist($audit);
        $em->flush();

        $statusLabel = $newStatus ? 'activada' : 'desactivada';

        return $this->handleResponse($request, true, sprintf('La organización "%s" ha sido %s.', $tenant->getName(), $statusLabel), redirectRoute: 'app_admin_organization_index');
    }

    /**
     * Eliminar una organización.
     */
    #[Route('/organizations/{id}/delete', name: 'app_admin_organization_delete', methods: ['POST'])]
    public function organizationDelete(
        string $id,
        Request $request,
        TenantRepository $tenantRepository,
        EntityManagerInterface $em,
        CsrfTokenManagerInterface $csrfManager,
    ): Response {
        /** @var User|null $currentUser */
        $currentUser = $this->getUser();
        if (!$currentUser) {
            return $this->redirectToRoute('app_login');
        }

        try {
            $uuid = Uuid::fromString($id);
            $tenant = $tenantRepository->find($uuid);
        } catch (\InvalidArgumentException) {
            return $this->handleResponse($request, false, 'Identificador de organización inválido.', redirectRoute: 'app_admin_organization_index');
        }

        if (!$tenant) {
            return $this->handleResponse($request, false, 'La organización no existe o ya fue eliminada.', redirectRoute: 'app_admin_organization_index');
        }

        $token = (string) $request->request->get('_csrf_token');
        if (!$csrfManager->isTokenValid(new CsrfToken('delete_organization_' . $id, $token))) {
            return $this->handleResponse($request, false, 'Token de seguridad inválido.', redirectRoute: 'app_admin_organization_index');
        }

        // Protección 1: No eliminar la organización del usuario autenticado
        if ($currentUser->getTenant()?->getId()?->equals($tenant->getId())) {
            return $this->handleResponse($request, false, 'No puede eliminar la organización a la que pertenece su sesión actual.', redirectRoute: 'app_admin_organization_index');
        }

        // Protección 2: No eliminar si tiene usuarios vinculados
        if ($tenant->getUsers()->count() > 0) {
            return $this->handleResponse(
                $request,
                false,
                sprintf('No es posible eliminar "%s" porque cuenta con %d usuario(s) vinculado(s). Reasigne los usuarios o desactive la organización.', $tenant->getName(), $tenant->getUsers()->count()),
                redirectRoute: 'app_admin_organization_index'
            );
        }

        $tenantName = $tenant->getName() ?? 'Sin nombre';
        $fallbackTenant = $currentUser->getTenant() ?? $tenant;

        // Auditoría previa a la eliminación
        $audit = new AuditLog();
        $audit->setTenant($fallbackTenant);
        $audit->setUser($currentUser);
        $audit->setAction('DELETE_ORGANIZATION');
        $audit->setEntityType('Tenant');
        $audit->setEntityId($tenant->getId());
        $audit->setOldValues([
            'name' => $tenantName,
            'domain' => $tenant->getDomain(),
        ]);
        $em->persist($audit);

        $em->remove($tenant);
        $em->flush();

        return $this->handleResponse($request, true, sprintf('Organización "%s" eliminada permanentemente.', $tenantName), redirectRoute: 'app_admin_organization_index');
    }

    /**
     * Vista principal del catálogo de Roles y Permisos.
     */
    #[Route('/roles', name: 'app_admin_role_index', methods: ['GET'])]
    public function roleIndex(
        RoleRepository $roleRepository,
        PermissionRepository $permissionRepository,
        UserRepository $userRepository,
    ): Response {
        /** @var User|null $currentUser */
        $currentUser = $this->getUser();
        if (!$currentUser) {
            return $this->redirectToRoute('app_login');
        }

        $tenant = $currentUser->getTenant();
        // Cargar roles del tenant del usuario o roles globales
        if ($tenant) {
            $roles = $roleRepository->findBy(['tenant' => [$tenant, null]], ['name' => 'ASC']);
        } else {
            $roles = $roleRepository->findBy([], ['name' => 'ASC']);
        }

        $allPermissions = $permissionRepository->findBy([], ['id' => 'ASC']);

        // Agrupación organizada de permisos por módulo funcional
        $permissionGroups = [
            'users' => [
                'title' => 'Gestión de Usuarios y Accesos',
                'description' => 'Permisos sobre cuentas de usuario, asignación de perfiles y roles',
                'badge' => 'Usuarios',
                'icon' => 'users',
                'permissions' => [],
            ],
            'tickets' => [
                'title' => 'Mesa de Ayuda (Tickets)',
                'description' => 'Apertura, atención, derivación y resolución de incidentes',
                'badge' => 'Tickets',
                'icon' => 'tag',
                'permissions' => [],
            ],
            'cmdb' => [
                'title' => 'Infraestructura & Activos (CMDB)',
                'description' => 'Gestión de elementos de configuración, servidores y topologías',
                'badge' => 'CMDB',
                'icon' => 'server',
                'permissions' => [],
            ],
            'sla' => [
                'title' => 'Tiempos de Atención (SLA)',
                'description' => 'Administración de políticas, plazos contractuales y escalamientos',
                'badge' => 'SLA',
                'icon' => 'clock',
                'permissions' => [],
            ],
            'operations' => [
                'title' => 'Operaciones & Comité CAB',
                'description' => 'Aprobación de cambios, evaluación de impacto y mantenimientos',
                'badge' => 'CAB',
                'icon' => 'git-commit',
                'permissions' => [],
            ],
            'wiki' => [
                'title' => 'Guías & Base de Conocimiento',
                'description' => 'Creación y publicación de artículos técnicos y autoservicio',
                'badge' => 'Wiki',
                'icon' => 'book',
                'permissions' => [],
            ],
        ];

        foreach ($allPermissions as $perm) {
            $code = $perm->getCode();
            if (str_starts_with($code, 'users.') || str_starts_with($code, 'roles.')) {
                $permissionGroups['users']['permissions'][] = $perm;
            } elseif (str_starts_with($code, 'tickets.')) {
                $permissionGroups['tickets']['permissions'][] = $perm;
            } elseif (str_starts_with($code, 'cmdb.')) {
                $permissionGroups['cmdb']['permissions'][] = $perm;
            } elseif (str_starts_with($code, 'sla.')) {
                $permissionGroups['sla']['permissions'][] = $perm;
            } elseif (str_starts_with($code, 'changes.')) {
                $permissionGroups['operations']['permissions'][] = $perm;
            } elseif (str_starts_with($code, 'wiki.')) {
                $permissionGroups['wiki']['permissions'][] = $perm;
            } else {
                $permissionGroups['users']['permissions'][] = $perm;
            }
        }

        $totalRoles = count($roles);
        $assignedRoles = count(array_filter($roles, fn(Role $r) => $r->getUsers()->count() > 0));
        $unassignedRoles = $totalRoles - $assignedRoles;
        $totalPermissions = count($allPermissions);

        return $this->render('admin/role/index.html.twig', [
            'roles' => $roles,
            'allPermissions' => $allPermissions,
            'permissionGroups' => $permissionGroups,
            'stats' => [
                'totalRoles' => $totalRoles,
                'assignedRoles' => $assignedRoles,
                'unassignedRoles' => $unassignedRoles,
                'totalPermissions' => $totalPermissions,
            ],
        ]);
    }

    /**
     * Consulta AJAX de detalles de un rol con sus permisos y usuarios asignados.
     */
    #[Route('/roles/{id}/detail', name: 'app_admin_role_detail', methods: ['GET'])]
    public function roleDetail(
        int $id,
        RoleRepository $roleRepository,
    ): JsonResponse {
        $role = $roleRepository->find($id);
        if (!$role) {
            return new JsonResponse(['success' => false, 'message' => 'Rol no encontrado.'], Response::HTTP_NOT_FOUND);
        }

        $users = [];
        foreach ($role->getUsers() as $user) {
            $users[] = [
                'id' => (string) $user->getId(),
                'name' => $user->getName() ?? $user->getUserIdentifier(),
                'email' => $user->getEmail(),
                'status' => $user->isStatus(),
            ];
        }

        $permissions = [];
        $permissionIds = [];
        foreach ($role->getPermissions() as $perm) {
            $permissionIds[] = $perm->getId();
            $permissions[] = [
                'id' => $perm->getId(),
                'name' => $perm->getName(),
                'code' => $perm->getCode(),
            ];
        }

        return new JsonResponse([
            'success' => true,
            'role' => [
                'id' => $role->getId(),
                'name' => $role->getName(),
                'usersCount' => $role->getUsers()->count(),
                'users' => $users,
                'permissionIds' => $permissionIds,
                'permissions' => $permissions,
                'isSuperAdmin' => ($role->getName() === 'Super Admin'),
            ],
        ]);
    }

    /**
     * Registro de un nuevo rol con permisos seleccionados.
     */
    #[Route('/roles/create', name: 'app_admin_role_create', methods: ['POST'])]
    public function roleCreate(
        Request $request,
        RoleRepository $roleRepository,
        PermissionRepository $permissionRepository,
        EntityManagerInterface $em,
        CsrfTokenManagerInterface $csrfManager,
    ): Response {
        /** @var User|null $currentUser */
        $currentUser = $this->getUser();
        if (!$currentUser) {
            return $this->redirectToRoute('app_login');
        }

        $token = (string) $request->request->get('_csrf_token');
        if (!$csrfManager->isTokenValid(new CsrfToken('create_role', $token))) {
            return $this->handleResponse($request, false, 'Token de seguridad inválido.', Response::HTTP_BAD_REQUEST, 'app_admin_role_index');
        }

        $name = trim((string) $request->request->get('name'));
        if (empty($name)) {
            return $this->handleResponse($request, false, 'El nombre del rol es obligatorio.', Response::HTTP_UNPROCESSABLE_ENTITY, 'app_admin_role_index');
        }

        if (mb_strlen($name) > 60) {
            return $this->handleResponse($request, false, 'El nombre del rol no debe exceder 60 caracteres.', Response::HTTP_UNPROCESSABLE_ENTITY, 'app_admin_role_index');
        }

        $tenant = $currentUser->getTenant();
        // Verificar si ya existe un rol con el mismo nombre para este tenant
        $existing = $roleRepository->findOneBy(['name' => $name, 'tenant' => $tenant]);
        if ($existing) {
            return $this->handleResponse($request, false, sprintf('Ya existe un rol con el nombre "%s".', $name), Response::HTTP_CONFLICT, 'app_admin_role_index');
        }

        $role = new Role();
        $role->setName($name);
        $role->setTenant($tenant);

        $permissionIds = (array) $request->request->all('permissions');
        $permissionCodes = [];
        foreach ($permissionIds as $pId) {
            $permission = $permissionRepository->find((int) $pId);
            if ($permission) {
                $role->addPermission($permission);
                $permissionCodes[] = $permission->getCode();
            }
        }

        $em->persist($role);
        $em->flush();

        // Registro de Auditoría
        $audit = new AuditLog();
        $audit->setTenant($tenant);
        $audit->setUser($currentUser);
        $audit->setAction('CREATE_ROLE');
        $audit->setEntityType('Role');
        $audit->setNewValues([
            'name' => $name,
            'permissions_count' => count($permissionCodes),
            'permissions' => $permissionCodes,
        ]);
        $em->persist($audit);
        $em->flush();

        return $this->handleResponse($request, true, sprintf('Rol "%s" registrado exitosamente.', $name), redirectRoute: 'app_admin_role_index');
    }

    /**
     * Edición de un rol existente y actualización de sus permisos.
     */
    #[Route('/roles/{id}/edit', name: 'app_admin_role_edit', methods: ['POST'])]
    public function roleEdit(
        int $id,
        Request $request,
        RoleRepository $roleRepository,
        PermissionRepository $permissionRepository,
        EntityManagerInterface $em,
        CsrfTokenManagerInterface $csrfManager,
    ): Response {
        /** @var User|null $currentUser */
        $currentUser = $this->getUser();
        if (!$currentUser) {
            return $this->redirectToRoute('app_login');
        }

        $token = (string) $request->request->get('_csrf_token');
        if (!$csrfManager->isTokenValid(new CsrfToken('edit_role', $token)) && !$csrfManager->isTokenValid(new CsrfToken('edit_role_' . $id, $token))) {
            return $this->handleResponse($request, false, 'Token de seguridad inválido.', Response::HTTP_BAD_REQUEST, 'app_admin_role_index');
        }

        $role = $roleRepository->find($id);
        if (!$role) {
            return $this->handleResponse($request, false, 'Rol no encontrado.', Response::HTTP_NOT_FOUND, 'app_admin_role_index');
        }

        $name = trim((string) $request->request->get('name'));
        if (empty($name)) {
            return $this->handleResponse($request, false, 'El nombre del rol es obligatorio.', Response::HTTP_UNPROCESSABLE_ENTITY, 'app_admin_role_index');
        }

        if (mb_strlen($name) > 60) {
            return $this->handleResponse($request, false, 'El nombre del rol no debe exceder 60 caracteres.', Response::HTTP_UNPROCESSABLE_ENTITY, 'app_admin_role_index');
        }

        $tenant = $currentUser->getTenant();
        // Verificar duplicado excluyendo el rol actual
        $existing = $roleRepository->findOneBy(['name' => $name, 'tenant' => $tenant]);
        if ($existing && $existing->getId() !== $role->getId()) {
            return $this->handleResponse($request, false, sprintf('Ya existe otro rol con el nombre "%s".', $name), Response::HTTP_CONFLICT, 'app_admin_role_index');
        }

        $oldName = $role->getName();
        $oldPermissions = array_map(fn(Permission $p) => $p->getCode(), $role->getPermissions()->toArray());

        $role->setName($name);

        // Actualizar permisos
        $role->getPermissions()->clear();
        $permissionIds = (array) $request->request->all('permissions');
        $newPermissions = [];
        foreach ($permissionIds as $pId) {
            $permission = $permissionRepository->find((int) $pId);
            if ($permission) {
                $role->addPermission($permission);
                $newPermissions[] = $permission->getCode();
            }
        }

        $em->flush();

        // Registro de Auditoría
        $audit = new AuditLog();
        $audit->setTenant($tenant ?? $role->getTenant());
        $audit->setUser($currentUser);
        $audit->setAction('UPDATE_ROLE');
        $audit->setEntityType('Role');
        $audit->setOldValues([
            'name' => $oldName,
            'permissions' => $oldPermissions,
        ]);
        $audit->setNewValues([
            'name' => $name,
            'permissions' => $newPermissions,
        ]);
        $em->persist($audit);
        $em->flush();

        return $this->handleResponse($request, true, sprintf('Rol "%s" actualizado exitosamente.', $name), redirectRoute: 'app_admin_role_index');
    }

    /**
     * Eliminación de un rol del sistema.
     */
    #[Route('/roles/{id}/delete', name: 'app_admin_role_delete', methods: ['POST'])]
    public function roleDelete(
        int $id,
        Request $request,
        RoleRepository $roleRepository,
        EntityManagerInterface $em,
        CsrfTokenManagerInterface $csrfManager,
    ): Response {
        /** @var User|null $currentUser */
        $currentUser = $this->getUser();
        if (!$currentUser) {
            return $this->redirectToRoute('app_login');
        }

        $token = (string) $request->request->get('_csrf_token');
        if (!$csrfManager->isTokenValid(new CsrfToken('delete_role', $token)) && !$csrfManager->isTokenValid(new CsrfToken('delete_role_' . $id, $token))) {
            return $this->handleResponse($request, false, 'Token de seguridad inválido.', Response::HTTP_BAD_REQUEST, 'app_admin_role_index');
        }

        $role = $roleRepository->find($id);
        if (!$role) {
            return $this->handleResponse($request, false, 'Rol no encontrado.', Response::HTTP_NOT_FOUND, 'app_admin_role_index');
        }

        // Proteger el rol 'Super Admin'
        if ($role->getName() === 'Super Admin') {
            return $this->handleResponse($request, false, 'El rol "Super Admin" es el rol principal del sistema y no puede ser eliminado.', Response::HTTP_FORBIDDEN, 'app_admin_role_index');
        }

        // Validar si tiene usuarios asignados
        $usersCount = $role->getUsers()->count();
        if ($usersCount > 0) {
            return $this->handleResponse(
                $request,
                false,
                sprintf('No se puede eliminar el rol "%s" porque está asignado a %d usuario(s). Reasigna los usuarios a otro rol antes de proceder.', $role->getName(), $usersCount),
                Response::HTTP_CONFLICT,
                'app_admin_role_index'
            );
        }

        $roleName = $role->getName();
        $tenant = $role->getTenant() ?? $currentUser->getTenant();

        // Registro de Auditoría
        $audit = new AuditLog();
        $audit->setTenant($tenant);
        $audit->setUser($currentUser);
        $audit->setAction('DELETE_ROLE');
        $audit->setEntityType('Role');
        $audit->setOldValues([
            'role_id' => $role->getId(),
            'name' => $roleName,
        ]);
        $em->persist($audit);

        $em->remove($role);
        $em->flush();

        return $this->handleResponse($request, true, sprintf('Rol "%s" eliminado exitosamente.', $roleName), redirectRoute: 'app_admin_role_index');
    }

    /**
     * Vista principal del submódulo de Registro de Auditoría.
     */
    #[Route('/audit', name: 'app_admin_audit_index', methods: ['GET'])]
    public function auditIndex(
        AuditLogRepository $auditLogRepository,
    ): Response {
        /** @var User|null $currentUser */
        $currentUser = $this->getUser();
        if (!$currentUser) {
            return $this->redirectToRoute('app_login');
        }

        $logs = $auditLogRepository->findRecentWithRelations(150);
        $stats = $auditLogRepository->getStatistics();

        // Extraer tipos de entidades únicos para el filtro con su traducción al español
        $rawEntities = array_values(array_unique(array_filter(array_map(
            static fn (AuditLog $log) => $log->getEntityType(),
            $logs
        ))));
        sort($rawEntities);

        $entities = [];
        foreach ($rawEntities as $rawEntity) {
            $entities[$rawEntity] = AuditLog::translateEntityType($rawEntity);
        }

        return $this->render('admin/audit/index.html.twig', [
            'logs' => $logs,
            'stats' => $stats,
            'entities' => $entities,
        ]);
    }

    /**
     * Detalle JSON de un registro de auditoría para el modal de inspección.
     */
    #[Route('/audit/{id}/detail', name: 'app_admin_audit_detail', methods: ['GET'])]
    public function auditDetail(
        string $id,
        AuditLogRepository $auditLogRepository,
    ): JsonResponse {
        /** @var User|null $currentUser */
        $currentUser = $this->getUser();
        if (!$currentUser) {
            return new JsonResponse(['success' => false, 'message' => 'No autenticado'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $uuid = Uuid::fromString($id);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['success' => false, 'message' => 'Identificador no válido'], Response::HTTP_BAD_REQUEST);
        }

        /** @var AuditLog|null $log */
        $log = $auditLogRepository->find($uuid);
        if (!$log) {
            return new JsonResponse(['success' => false, 'message' => 'Registro de auditoría no encontrado'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse([
            'success' => true,
            'log' => [
                'id' => $log->getId()?->toRfc4122(),
                'action' => $log->getActionLabel(),
                'actionRaw' => $log->getAction(),
                'entityType' => $log->getEntityTypeLabel(),
                'entityTypeRaw' => $log->getEntityType(),
                'entityId' => $log->getEntityId()?->toRfc4122(),
                'ipAddress' => $log->getIpAddress() ?: '127.0.0.1',
                'createdAt' => $log->getCreatedAt()->format('Y-m-d H:i:s'),
                'createdAtHuman' => $log->getCreatedAt()->format('d/m/Y H:i:s'),
                'user' => $log->getUser() ? [
                    'id' => $log->getUser()->getId()?->toRfc4122(),
                    'name' => $log->getUser()->getName() ?: $log->getUser()->getUsername(),
                    'email' => $log->getUser()->getEmail(),
                ] : null,
                'tenant' => $log->getTenant() ? [
                    'id' => $log->getTenant()->getId()?->toRfc4122(),
                    'name' => $log->getTenant()->getName(),
                ] : null,
                'oldValues' => $log->getOldValues(),
                'newValues' => $log->getNewValues(),
                'formattedOldValues' => AuditLog::formatValuesInSpanish($log->getOldValues()),
                'formattedNewValues' => AuditLog::formatValuesInSpanish($log->getNewValues()),
            ],
        ]);
    }

    /**
     * Respuesta unificada para Turbo/Fetch y envíos tradicionales.
     */
    private function handleResponse(
        Request $request,
        bool $success,
        string $message,
        int $status = Response::HTTP_OK,
        string $redirectRoute = 'app_admin_organization_index'
    ): Response {
        if ($request->isXmlHttpRequest() || str_contains((string) $request->headers->get('Accept'), 'application/json')) {
            return new JsonResponse(['success' => $success, 'message' => $message], $success ? $status : Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->addFlash($success ? 'success' : 'error', $message);

        return $this->redirectToRoute($redirectRoute);
    }
}
