<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Setup\Patch\Data;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sutunam\CmsDataSync\Helper\Data;
use Sutunam\CmsDataSync\Setup\Patch\Data\InitIdentifierForExistedCMS;

class InitIdentifierForExistedCMSTest extends TestCase
{
    /**
     * Calls of startSetup()/endSetup() on the setup connection
     *
     * @var string[]
     */
    private $setupCalls = [];

    /**
     * Create the module data setup recording the start and end of the setup
     *
     * @return ModuleDataSetupInterface
     */
    private function createModuleDataSetup(): ModuleDataSetupInterface
    {
        $this->setupCalls = [];
        $setupConnection = $this->createStub(AdapterInterface::class);
        foreach (['startSetup', 'endSetup'] as $method) {
            $setupConnection->method($method)->willReturnCallback(
                function () use ($method, $setupConnection) {
                    $this->setupCalls[] = $method;
                    return $setupConnection;
                }
            );
        }
        $moduleDataSetup = $this->createStub(ModuleDataSetupInterface::class);
        $moduleDataSetup->method('getConnection')->willReturn($setupConnection);

        return $moduleDataSetup;
    }

    /**
     * Create the resource connection whose adapter selects widget instances without identifier
     *
     * @param AdapterInterface $connection
     * @return ResourceConnection
     */
    private function createResourceConnection(AdapterInterface $connection): ResourceConnection
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(
            static function ($name) {
                return 'm_' . $name;
            }
        );

        return $resource;
    }

    /**
     * Create a select expecting the widget instances without identifier
     *
     * @return Select
     */
    private function createSelect(): Select
    {
        $select = $this->createMock(Select::class);
        $select->expects($this->once())
            ->method('from')
            ->with('m_widget_instance', ['instance_id', 'title'])
            ->willReturnSelf();
        $select->expects($this->once())->method('where')->with('identifier IS NULL')->willReturnSelf();

        return $select;
    }

    /**
     * The patch has no dependency nor alias
     *
     * @return void
     */
    public function testDependenciesAndAliases(): void
    {
        $patch = new InitIdentifierForExistedCMS(
            $this->createStub(Data::class),
            $this->createStub(ResourceConnection::class),
            $this->createStub(ModuleDataSetupInterface::class),
            $this->createStub(LoggerInterface::class)
        );

        $this->assertSame([], InitIdentifierForExistedCMS::getDependencies());
        $this->assertSame([], $patch->getAliases());
    }

    /**
     * An identifier is generated from the title of each widget instance without identifier
     *
     * @return void
     */
    public function testIdentifiersAreGenerated(): void
    {
        $select = $this->createSelect();
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects($this->once())->method('fetchAll')->with($select)->willReturn([
            ['instance_id' => '3', 'title' => 'Home Banner'],
            ['instance_id' => '7', 'title' => 'Footer links'],
        ]);
        $connection->expects($this->once())
            ->method('insertOnDuplicate')
            ->with(
                'm_widget_instance',
                [
                    ['instance_id' => 3, 'identifier' => 'home-banner'],
                    ['instance_id' => 7, 'identifier' => 'footer-links'],
                ],
                ['identifier']
            )
            ->willReturn(2);
        $dataHelper = $this->createStub(Data::class);
        $dataHelper->method('generateIdentifier')->willReturnMap([
            ['Home Banner', 'home-banner'],
            ['Footer links', 'footer-links'],
        ]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('critical');

        $patch = new InitIdentifierForExistedCMS(
            $dataHelper,
            $this->createResourceConnection($connection),
            $this->createModuleDataSetup(),
            $logger
        );

        $this->assertSame($patch, $patch->apply());
        $this->assertSame(['startSetup', 'endSetup'], $this->setupCalls);
    }

    /**
     * A database error is logged and the setup is ended
     *
     * @return void
     */
    public function testDatabaseErrorIsLogged(): void
    {
        $connection = $this->createStub(AdapterInterface::class);
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection->method('select')->willReturn($select);
        $connection->method('fetchAll')->willReturn([['instance_id' => '3', 'title' => 'Home Banner']]);
        $connection->method('insertOnDuplicate')->willThrowException(new \RuntimeException('Duplicate key'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('critical')
            ->with('Error updating widget identifiers: Duplicate key');

        $patch = new InitIdentifierForExistedCMS(
            $this->createStub(Data::class),
            $this->createResourceConnection($connection),
            $this->createModuleDataSetup(),
            $logger
        );

        $this->assertSame($patch, $patch->apply());
        $this->assertSame(['startSetup', 'endSetup'], $this->setupCalls);
    }

    /**
     * Without widget instance to update nothing is written and the setup is ended
     *
     * @return void
     */
    public function testNothingToUpdate(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($this->createSelect());
        $connection->method('fetchAll')->willReturn([]);
        $connection->expects($this->never())->method('insertOnDuplicate');

        $patch = new InitIdentifierForExistedCMS(
            $this->createStub(Data::class),
            $this->createResourceConnection($connection),
            $this->createModuleDataSetup(),
            $this->createStub(LoggerInterface::class)
        );

        $this->assertSame($patch, $patch->apply());
        $this->assertSame(['startSetup', 'endSetup'], $this->setupCalls);
    }
}
