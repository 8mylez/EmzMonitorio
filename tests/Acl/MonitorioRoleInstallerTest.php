<?php declare(strict_types=1);

namespace Emz\Monitorio\Tests\Acl;

use Emz\Monitorio\Acl\MonitorioRoleInstaller;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleCollection;
use Shopware\Core\Framework\Api\Acl\Role\AclRoleEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Reine Unit-Tests ohne Shopware-Kernel: das Repository ist ein Mock, die
 * Rolle ein echtes AclRoleEntity.
 */
final class MonitorioRoleInstallerTest extends TestCase
{
    /**
     * Leserechte, die die Monitorio-Pruefung "Preisuntergrenze" zusaetzlich
     * braucht: Sie liest ueber die Admin-API Staffelpreise, Regeln samt
     * Bedingungen und Produktsichtbarkeiten. Fehlt eines der Rechte, lehnt die
     * Admin-API die Abfrage ab.
     */
    private const PRICE_FLOOR_PRIVILEGES = [
        'product_price:read',
        'rule:read',
        'rule_condition:read',
        'product_visibility:read',
    ];

    /**
     * Im Admin zusaetzlich vergebenes Recht, das nie zur Monitorio-Rolle
     * gehoert - das Update darf es nicht anfassen.
     */
    private const FOREIGN_PRIVILEGE = 'system.clear_cache';

    /**
     * @dataProvider priceFloorPrivileges
     */
    public function testPrivilegesContainThePriceFloorReads(string $privilege): void
    {
        self::assertContains($privilege, MonitorioRoleInstaller::PRIVILEGES);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function priceFloorPrivileges(): iterable
    {
        foreach (self::PRICE_FLOOR_PRIVILEGES as $privilege) {
            yield $privilege => [$privilege];
        }
    }

    /**
     * Bestandsinstallationen haben die Rolle aus der Zeit vor den
     * Preisuntergrenzen-Rechten. EmzMonitorio::update() ruft ensureRole() - das
     * muss genau die fehlenden Rechte anhaengen, ohne die Rolle neu anzulegen
     * und ohne vorhandene Rechte zu entfernen.
     */
    public function testEnsureRoleAddsThePriceFloorReadsToAnExistingRoleAndKeepsForeignPrivileges(): void
    {
        $existing = [
            ...array_values(array_diff(MonitorioRoleInstaller::PRIVILEGES, self::PRICE_FLOOR_PRIVILEGES)),
            self::FOREIGN_PRIVILEGE,
        ];
        $role = $this->role($existing);

        $updates = null;
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturn($this->searchResultWith($role));
        $repository->expects(self::never())->method('create');
        $repository->expects(self::once())->method('update')->with(
            self::callback(static function (array $data) use (&$updates): bool {
                $updates = $data;

                return true;
            }),
            self::isInstanceOf(Context::class)
        );

        (new MonitorioRoleInstaller($repository))->ensureRole(Context::createDefaultContext());

        self::assertIsArray($updates, 'Die bestehende Rolle wurde nicht aktualisiert.');
        self::assertCount(1, $updates);
        self::assertSame($role->getId(), $updates[0]['id']);
        self::assertContains(self::FOREIGN_PRIVILEGE, $updates[0]['privileges']);
        // Reihenfolge ist egal, aber genau diese Menge: nichts fehlt, nichts doppelt.
        self::assertEqualsCanonicalizing(
            [...$existing, ...self::PRICE_FLOOR_PRIVILEGES],
            $updates[0]['privileges']
        );
    }

    /**
     * @param list<string> $privileges
     */
    private function role(array $privileges): AclRoleEntity
    {
        $role = new AclRoleEntity();
        $role->setId(Uuid::randomHex());
        $role->setName(MonitorioRoleInstaller::ROLE_NAME);
        $role->setPrivileges($privileges);

        return $role;
    }

    private function searchResultWith(AclRoleEntity $role): EntitySearchResult
    {
        return new EntitySearchResult(
            'acl_role',
            1,
            new AclRoleCollection([$role]),
            null,
            new Criteria(),
            Context::createDefaultContext()
        );
    }
}
