<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AuditLog;
use App\Entity\Permission;
use App\Entity\Role;
use App\Entity\Tenant;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AdminControllerTest extends WebTestCase
{
    private function createAuthenticatedUser(): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $email = 'admin_test@example.com';
        $user = $em->getRepository(User::class)->findOneBy(['email' => $email]);
        if (!$user) {
            $tenant = $em->getRepository(Tenant::class)->findOneBy([]) ?? new Tenant();
            if (!$tenant->getId()) {
                $tenant->setName('Admin Test Tenant');
                $tenant->setDomain('admintest');
                $tenant->setStatus(true);
                $em->persist($tenant);
            }

            $user = new User();
            $user->setName('Admin Test User');
            $user->setUsername('admin_test_user');
            $user->setEmail($email);
            $user->setTenant($tenant);
            $user->setPassword($hasher->hashPassword($user, 'Password123#'));
            $em->persist($user);
            $em->flush();
        }

        return $user;
    }

    public function testOrganizationsIndexRedirectsAnonymous(): void
    {
        $client = static::createClient();
        $client->request('GET', '/admin/organizations');

        $this->assertResponseRedirects('http://localhost/');
    }

    public function testOrganizationsIndexLoadsForAuthenticatedUser(): void
    {
        $client = static::createClient();
        $user = $this->createAuthenticatedUser();
        $client->loginUser($user);

        $crawler = $client->request('GET', '/admin/organizations');
        $this->assertResponseIsSuccessful();
        $this->assertAnySelectorTextContains('h1', 'Organizaciones');
        $this->assertSelectorExists('#organizationSearchInput');
        $this->assertSelectorExists('#organizationStatusFilter');
        $this->assertSelectorExists('#btnViewCards');
        $this->assertSelectorExists('#btnViewTable');
        $this->assertSelectorExists('#modalCreateOrganization');
        $this->assertSelectorExists('#modalDetailOrganization');
        $this->assertSelectorExists('#modalEditOrganization');
        $this->assertSelectorExists('#modalDeleteOrganization');
    }

    public function testOrganizationDetailReturnsJson(): void
    {
        $client = static::createClient();
        $user = $this->createAuthenticatedUser();
        $client->loginUser($user);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $tenant = $em->getRepository(Tenant::class)->findOneBy([]);
        $this->assertNotNull($tenant);

        $id = (string) $tenant->getId();
        $client->request('GET', '/admin/organizations/' . $id . '/detail');
        $this->assertResponseIsSuccessful();

        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertSame($id, $data['organization']['id']);
        $this->assertSame($tenant->getName(), $data['organization']['name']);
        $this->assertSame($tenant->getDomain(), $data['organization']['domain']);
        $this->assertArrayHasKey('users', $data['organization']);
    }

    public function testOrganizationDetailReturns404ForNonexistent(): void
    {
        $client = static::createClient();
        $user = $this->createAuthenticatedUser();
        $client->loginUser($user);

        $fakeId = '00000000-0000-0000-0000-000000000000';
        $client->request('GET', '/admin/organizations/' . $fakeId . '/detail');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testCreateOrganizationLifecycle(): void
    {
        $client = static::createClient();
        $user = $this->createAuthenticatedUser();
        $client->loginUser($user);

        $crawler = $client->request('GET', '/admin/organizations');
        $this->assertResponseIsSuccessful();

        $csrfToken = $crawler->filter('form[action*="organizations/create"] input[name="_csrf_token"]')->attr('value');
        $this->assertNotEmpty($csrfToken);

        $name = 'Organización de Prueba ' . uniqid();
        $domain = 'org-test-' . substr(md5(uniqid()), 0, 8);

        // 1. Crear
        $client->request('POST', '/admin/organizations/create', [
            '_csrf_token' => $csrfToken,
            'name' => $name,
            'domain' => $domain,
            'status' => '1',
        ]);

        $this->assertResponseRedirects('/admin/organizations');
        $client->followRedirect();

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $created = $em->getRepository(Tenant::class)->findOneBy(['domain' => $domain]);
        $this->assertNotNull($created);
        $this->assertSame($name, $created->getName());
        $this->assertTrue($created->isStatus());
        $id = (string) $created->getId();

        // 2. Obtener tokens CSRF para editar, toggle y eliminar
        $crawler = $client->request('GET', '/admin/organizations');
        $csrfJson = $crawler->filter('#csrfTokensOrgData')->text();
        $csrfTokens = json_decode($csrfJson, true);
        $editToken = $csrfTokens[$id]['edit'] ?? null;
        $deleteToken = $csrfTokens[$id]['delete'] ?? null;
        $toggleToken = $crawler->filter('form[action*="organizations/' . $id . '/toggle-status"] input[name="_csrf_token"]')->attr('value');

        $this->assertNotNull($editToken);
        $this->assertNotNull($deleteToken);
        $this->assertNotNull($toggleToken);

        // 3. Editar
        $updatedName = $name . ' (Actualizada)';
        $client->request('POST', '/admin/organizations/' . $id . '/edit', [
            '_csrf_token' => $editToken,
            'name' => $updatedName,
            'domain' => $domain,
            'status' => '1',
        ]);
        $this->assertResponseRedirects('/admin/organizations');
        $client->followRedirect();

        $em->clear();
        $updated = $em->getRepository(Tenant::class)->find($created->getId());
        $this->assertNotNull($updated);
        $this->assertSame($updatedName, $updated->getName());

        // 4. Alternar Estado (Desactivar)
        $client->request('POST', '/admin/organizations/' . $id . '/toggle-status', [
            '_csrf_token' => $toggleToken,
        ]);
        $this->assertResponseRedirects('/admin/organizations');
        $client->followRedirect();

        $em->clear();
        $toggled = $em->getRepository(Tenant::class)->find($created->getId());
        $this->assertNotNull($toggled);
        $this->assertFalse($toggled->isStatus());

        // 5. Eliminar (No tiene usuarios, debe permitir eliminar)
        $client->request('POST', '/admin/organizations/' . $id . '/delete', [
            '_csrf_token' => $deleteToken,
        ]);
        $this->assertResponseRedirects('/admin/organizations');
        $client->followRedirect();

        $em->clear();
        $deleted = $em->getRepository(Tenant::class)->find($created->getId());
        $this->assertNull($deleted);
    }

    public function testCannotDeleteCurrentTenant(): void
    {
        $client = static::createClient();
        $user = $this->createAuthenticatedUser();
        $client->loginUser($user);

        $currentTenant = $user->getTenant();
        $this->assertNotNull($currentTenant);
        $id = (string) $currentTenant->getId();

        $crawler = $client->request('GET', '/admin/organizations');
        $csrfJson = $crawler->filter('#csrfTokensOrgData')->text();
        $csrfTokens = json_decode($csrfJson, true);
        $deleteToken = $csrfTokens[$id]['delete'] ?? null;

        $client->request('POST', '/admin/organizations/' . $id . '/delete', [
            '_csrf_token' => $deleteToken,
        ]);

        $this->assertResponseRedirects('/admin/organizations');
        $client->followRedirect();

        // Debe seguir existiendo
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $stillExists = $em->getRepository(Tenant::class)->find($currentTenant->getId());
        $this->assertNotNull($stillExists);
    }

    public function testCannotCreateDuplicateDomain(): void
    {
        $client = static::createClient();
        $user = $this->createAuthenticatedUser();
        $client->loginUser($user);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $existing = $em->getRepository(Tenant::class)->findOneBy([]);
        $this->assertNotNull($existing);

        $crawler = $client->request('GET', '/admin/organizations');
        $csrfToken = $crawler->filter('form[action*="organizations/create"] input[name="_csrf_token"]')->attr('value');

        $client->request('POST', '/admin/organizations/create', [
            '_csrf_token' => $csrfToken,
            'name' => 'Duplicado Test',
            'domain' => $existing->getDomain(),
            'status' => '1',
        ]);

        $this->assertResponseRedirects('/admin/organizations');
        $crawlerAfter = $client->followRedirect();
        $this->assertSelectorExists('.app-flash-payload[data-type="error"]');
        $flashMessage = $crawlerAfter->filter('.app-flash-payload[data-type="error"]')->attr('data-message');
        $this->assertStringContainsString('Ya existe una organización registrada con el dominio', (string) $flashMessage);
    }

    public function testRolesIndexRedirectsAnonymous(): void
    {
        $client = static::createClient();
        $client->request('GET', '/admin/roles');

        $this->assertResponseRedirects('http://localhost/');
    }

    public function testRolesIndexLoadsForAuthenticatedUser(): void
    {
        $client = static::createClient();
        $user = $this->createAuthenticatedUser();
        $client->loginUser($user);

        $crawler = $client->request('GET', '/admin/roles');
        $this->assertResponseIsSuccessful();
        $this->assertAnySelectorTextContains('h1', 'Roles y Permisos');
        $this->assertSelectorExists('#roleSearchInput');
        $this->assertSelectorExists('#roleAssignmentFilter');
        $this->assertSelectorExists('#modalCreateRole');
        $this->assertSelectorExists('#modalDetailRole');
        $this->assertSelectorExists('#modalEditRole');
        $this->assertSelectorExists('#modalDeleteRole');
    }

    public function testRoleDetailReturnsJson(): void
    {
        $client = static::createClient();
        $user = $this->createAuthenticatedUser();
        $client->loginUser($user);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $role = $em->getRepository(Role::class)->findOneBy([]);
        if (!$role) {
            $role = new Role();
            $role->setName('Test Role');
            $em->persist($role);
            $em->flush();
        }
        $this->assertNotNull($role);

        $client->request('GET', '/admin/roles/' . $role->getId() . '/detail', [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertArrayHasKey('role', $data);
        $this->assertEquals($role->getId(), $data['role']['id']);
        $this->assertArrayHasKey('permissions', $data['role']);
    }

    public function testSuperAdminCannotBeDeleted(): void
    {
        $client = static::createClient();
        $user = $this->createAuthenticatedUser();
        $client->loginUser($user);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $superAdmin = $em->getRepository(Role::class)->findOneBy(['name' => 'Super Admin']);
        if (!$superAdmin) {
            $superAdmin = new Role();
            $superAdmin->setName('Super Admin');
            $em->persist($superAdmin);
            $em->flush();
        }

        $crawler = $client->request('GET', '/admin/roles');
        $csrfToken = $crawler->filter('#delete_csrf_token')->attr('value');

        $client->request('POST', '/admin/roles/' . $superAdmin->getId() . '/delete', [
            '_csrf_token' => $csrfToken,
        ]);

        $this->assertResponseRedirects('/admin/roles');
        $client->followRedirect();

        $em->clear();
        $stillExists = $em->getRepository(Role::class)->find($superAdmin->getId());
        $this->assertNotNull($stillExists);
    }

    public function testAuditIndexRedirectsAnonymous(): void
    {
        $client = static::createClient();
        $client->request('GET', '/admin/audit');

        $this->assertResponseRedirects('http://localhost/');
    }

    public function testAuditIndexLoadsForAuthenticatedUser(): void
    {
        $client = static::createClient();
        $user = $this->createAuthenticatedUser();
        $client->loginUser($user);

        $client->request('GET', '/admin/audit');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Registro de Auditoría & Trazabilidad');
        $this->assertSelectorExists('#auditTable');
        $this->assertSelectorExists('#modalAuditDetail');
    }

    public function testAuditDetailReturnsJson(): void
    {
        $client = static::createClient();
        $user = $this->createAuthenticatedUser();
        $client->loginUser($user);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $audit = $em->getRepository(AuditLog::class)->findOneBy([]);
        if (!$audit) {
            $audit = new AuditLog();
            $audit->setTenant($user->getTenant());
            $audit->setUser($user);
            $audit->setAction('TEST_AUDIT_ACTION');
            $audit->setEntityType('TestEntity');
            $audit->setOldValues(['key' => 'old_val']);
            $audit->setNewValues(['key' => 'new_val']);
            $em->persist($audit);
            $em->flush();
        }

        $client->request('GET', '/admin/audit/' . $audit->getId()->toRfc4122() . '/detail', [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertTrue($data['success']);
        $this->assertArrayHasKey('log', $data);
        $this->assertEquals($audit->getId()->toRfc4122(), $data['log']['id']);
        $this->assertEquals($audit->getActionLabel(), $data['log']['action']);
        $this->assertEquals($audit->getAction(), $data['log']['actionRaw']);
    }

    public function testAuditDetailNotFoundReturns404(): void
    {
        $client = static::createClient();
        $user = $this->createAuthenticatedUser();
        $client->loginUser($user);

        $client->request('GET', '/admin/audit/00000000-0000-0000-0000-000000000000/detail', [], [], [
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $this->assertResponseStatusCodeSame(404);
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertFalse($data['success']);
    }
}
