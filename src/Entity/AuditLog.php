<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AuditLogRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: AuditLogRepository::class)]
#[ORM\Table(name: 'audit_logs')]
#[ORM\Index(name: 'IDX_AUDIT_ENTITY', fields: ['entityType', 'entityId'])]
#[ORM\Index(name: 'IDX_AUDIT_TENANT', fields: ['tenant'])]
class AuditLog
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    private ?Uuid $id = null;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(name: 'tenant_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private ?Tenant $tenant = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    #[ORM\Column(length: 40)]
    #[Assert\NotBlank]
    private ?string $action = null;

    #[ORM\Column(name: 'entity_type', length: 60)]
    #[Assert\NotBlank]
    private ?string $entityType = null;

    #[ORM\Column(name: 'entity_id', type: UuidType::NAME, nullable: true)]
    private ?Uuid $entityId = null;

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(name: 'old_values', type: 'json', nullable: true)]
    private ?array $oldValues = null;

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(name: 'new_values', type: 'json', nullable: true)]
    private ?array $newValues = null;

    #[ORM\Column(name: 'ip_address', length: 45, nullable: true)]
    private ?string $ipAddress = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?Uuid
    {
        return $this->id;
    }

    public function getTenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function setTenant(?Tenant $tenant): static
    {
        $this->tenant = $tenant;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getAction(): ?string
    {
        return $this->action;
    }

    public function setAction(string $action): static
    {
        $this->action = strtoupper(trim($action));

        return $this;
    }

    public function getEntityType(): ?string
    {
        return $this->entityType;
    }

    public function setEntityType(string $entityType): static
    {
        $this->entityType = trim($entityType);

        return $this;
    }

    public function getEntityId(): ?Uuid
    {
        return $this->entityId;
    }

    public function setEntityId(?Uuid $entityId): static
    {
        $this->entityId = $entityId;

        return $this;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getOldValues(): ?array
    {
        return $this->oldValues;
    }

    /**
     * @param array<string, mixed>|null $oldValues
     */
    public function setOldValues(?array $oldValues): static
    {
        $this->oldValues = $oldValues;

        return $this;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getNewValues(): ?array
    {
        return $this->newValues;
    }

    /**
     * @param array<string, mixed>|null $newValues
     */
    public function setNewValues(?array $newValues): static
    {
        $this->newValues = $newValues;

        return $this;
    }

    public function getIpAddress(): ?string
    {
        return $this->ipAddress;
    }

    public function setIpAddress(?string $ipAddress): static
    {
        $this->ipAddress = $ipAddress;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    /**
     * Retorna la etiqueta legible en español para la acción auditada.
     */
    public function getActionLabel(): string
    {
        $actions = [
            // Organizaciones
            'CREATE_ORGANIZATION' => 'Creación de Organización',
            'UPDATE_ORGANIZATION' => 'Actualización de Organización',
            'TOGGLE_STATUS_ORGANIZATION' => 'Cambio de Estado de Organización',
            'DELETE_ORGANIZATION' => 'Eliminación de Organización',

            // Roles y Permisos
            'CREATE_ROLE' => 'Creación de Rol',
            'UPDATE_ROLE' => 'Actualización de Rol',
            'DELETE_ROLE' => 'Eliminación de Rol',

            // Usuarios
            'CREATE_USER' => 'Creación de Usuario',
            'UPDATE_USER' => 'Actualización de Usuario',
            'DELETE_USER' => 'Eliminación de Usuario',
            'TOGGLE_USER_STATUS' => 'Cambio de Estado de Usuario',

            // Base de Conocimiento (Guías y Procedimientos)
            'CREATE_GUIDE_ARTICLE' => 'Creación de Guía',
            'UPDATE_GUIDE_ARTICLE' => 'Actualización de Guía',
            'DELETE_GUIDE_ARTICLE' => 'Eliminación de Guía',
            'CREATE_PROCEDURE_ARTICLE' => 'Creación de Procedimiento',
            'UPDATE_PROCEDURE_ARTICLE' => 'Actualización de Procedimiento',
            'DELETE_PROCEDURE_ARTICLE' => 'Eliminación de Procedimiento',
            'EXECUTE_PROCEDURE' => 'Ejecución de Procedimiento',
            'EXECUTE_PROCEDURE_AI_AGENT' => 'Ejecución de Procedimiento',

            // Operaciones - Problemas
            'CREATE_OPERATION_PROBLEM' => 'Registro de Problema',
            'EDIT_OPERATION_PROBLEM' => 'Edición de Problema',
            'DELETE_OPERATION_PROBLEM' => 'Eliminación de Problema',

            // Operaciones - Cambios (CAB)
            'CREATE_OPERATION_CHANGE' => 'Solicitud de Cambio CAB',
            'UPDATE_OPERATION_CHANGE' => 'Actualización de Cambio CAB',
            'EVALUATE_OPERATION_CHANGE' => 'Evaluación de Cambio CAB',
            'DELETE_OPERATION_CHANGE' => 'Eliminación de Cambio CAB',

            // Operaciones - Mantenimientos
            'SCHEDULE_OPERATION_MAINTENANCE' => 'Programación de Mantenimiento',
            'RESCHEDULE_OPERATION_MAINTENANCE' => 'Reprogramación de Mantenimiento',

            // SLA y Tickets
            'ESCALAR_TICKET_SLA' => 'Escalamiento de Ticket SLA',
            'CREAR_POLITICA_SLA' => 'Creación de Política SLA',
            'ACTUALIZAR_POLITICA_SLA' => 'Actualización de Política SLA',
            'ELIMINAR_POLITICA_SLA' => 'Eliminación de Política SLA',
        ];

        if (isset($actions[$this->action])) {
            return $actions[$this->action];
        }

        $label = str_replace(['_', '-'], ' ', $this->action);

        return mb_convert_case(mb_strtolower($label), MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * Traduce el identificador de la entidad a español amigable.
     */
    public static function translateEntityType(string $type): string
    {
        $entities = [
            'Tenant' => 'Organización',
            'Role' => 'Rol de Acceso',
            'User' => 'Usuario',
            'WikiArticle' => 'Base de Conocimiento',
            'Problem' => 'Gestión de Problemas',
            'Change' => 'Control de Cambios (CAB)',
            'Ticket' => 'Ticket de Soporte',
            'SlaPolicy' => 'Política SLA',
            'Asset' => 'Activo / CMDB',
            'Maintenance' => 'Mantenimiento',
        ];

        return $entities[$type] ?? $type;
    }

    /**
     * Retorna la etiqueta legible en español para el tipo de entidad.
     */
    public function getEntityTypeLabel(): string
    {
        return self::translateEntityType($this->entityType);
    }

    /**
     * Traduce los nombres de atributos/campos de base de datos a español.
     */
    public static function translateAttribute(string $attribute): string
    {
        $map = [
            'name' => 'Nombre',
            'domain' => 'Dominio',
            'status' => 'Estado',
            'title' => 'Título',
            'description' => 'Descripción',
            'content' => 'Contenido',
            'priority' => 'Prioridad',
            'category' => 'Categoría',
            'impact' => 'Impacto',
            'urgency' => 'Urgencia',
            'resolution' => 'Resolución',
            'permissions' => 'Permisos',
            'roles' => 'Roles',
            'email' => 'Correo Electrónico',
            'username' => 'Nombre de Usuario',
            'active' => 'Activo',
            'isActive' => 'Estado Activo',
            'type' => 'Tipo',
            'code' => 'Código',
            'scheduledAt' => 'Fecha Programada',
            'startAt' => 'Fecha de Inicio',
            'endAt' => 'Fecha de Finalización',
            'changeType' => 'Tipo de Cambio',
            'reason' => 'Motivo',
            'notes' => 'Notas',
            'ipAddress' => 'Dirección IP',
            'createdAt' => 'Fecha de Creación',
            'updatedAt' => 'Fecha de Actualización',
            'ticket' => 'Ticket Asociado',
            'user' => 'Usuario Responsable',
            'tenant' => 'Organización',
        ];

        return $map[$attribute] ?? mb_convert_case(str_replace(['_', '-'], ' ', $attribute), MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * Convierte los datos de atributos a un arreglo con claves en español y valores legibles.
     *
     * @param array<string, mixed>|null $values
     * @return array<string, mixed>
     */
    public static function formatValuesInSpanish(?array $values): array
    {
        if (!$values) {
            return [];
        }

        $formatted = [];
        foreach ($values as $key => $value) {
            $label = self::translateAttribute((string) $key);
            if (is_bool($value)) {
                $val = $value ? 'Activo' : 'Inactivo';
            } elseif (is_null($value)) {
                $val = 'Sin definir';
            } elseif (is_array($value)) {
                $items = [];
                foreach ($value as $k => $v) {
                    if (is_scalar($v)) {
                        $items[] = (string) $v;
                    } else {
                        $items[] = json_encode($v, JSON_UNESCAPED_UNICODE);
                    }
                }
                $val = implode(', ', $items);
            } else {
                $val = (string) $value;
            }
            $formatted[$label] = $val;
        }

        return $formatted;
    }
}
