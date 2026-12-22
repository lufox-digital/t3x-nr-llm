<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Functional\Provider;

use Netresearch\NrLlm\Controller\Backend\ModelTestController;
use Netresearch\NrLlm\DependencyInjection\ProviderCompilerPass;
use Netresearch\NrLlm\Domain\ValueObject\Decision\DecisionSubject;
use Netresearch\NrLlm\Form\Tca\ProviderAdapterItems;
use Netresearch\NrLlm\Provider\ProviderAdapterRegistry;
use Netresearch\NrLlm\Service\Decision\DecisionRequest;
use Netresearch\NrLlm\Service\Decision\DecisionServiceInterface;
use Netresearch\NrLlm\Service\Decision\Profile\BuiltinDecisionProfileProvider;
use Netresearch\NrLlm\Service\LlmServiceManager;
use Netresearch\NrLlm\Service\Telemetry\ProviderRetryCounter;
use Netresearch\NrLlm\Tests\Fixtures\Provider\FixtureDecisionProvider;
use Netresearch\NrLlm\Tests\Functional\DestroysServicesOfThePreviousTest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Schema\Struct\SelectItem;
use TYPO3\CMS\Core\Utility\ArrayUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

use const E_WARNING;

/**
 * An extension outside this package registers an adapter type by tag, and a
 * provider record with that type is served by its adapter (ADR-335).
 *
 * Extends {@see FunctionalTestCase} directly rather than the project base,
 * whose setUp() turns a container-compile failure into a skipped test; same
 * scoped HashService suppression as the other container wiring tests.
 */
#[CoversClass(ProviderCompilerPass::class)]
#[CoversClass(ProviderAdapterRegistry::class)]
#[CoversClass(ProviderAdapterItems::class)]
final class ThirdPartyAdapterTypeTest extends FunctionalTestCase
{
    use DestroysServicesOfThePreviousTest;

    private const ADAPTER_TYPE = 'fixture_decision';

    /** @var non-empty-string[] */
    protected array $testExtensionsToLoad = [
        'netresearch/nr-vault',
        'netresearch/nr-llm',
        'typo3conf/ext/nr_llm/Tests/Functional/Fixtures/Extensions/nrllm_adapter_fixture',
    ];

    /** @var non-empty-string[] */
    protected array $coreExtensionsToLoad = [
        'extbase',
        'fluid',
    ];

    protected function setUp(): void
    {
        set_error_handler(
            static fn (int $errno, string $errstr, string $errfile): bool => str_contains($errfile, 'Crypto/HashService.php')
                && (str_contains($errstr, 'TYPO3_CONF_VARS') || str_contains($errstr, 'array offset')),
            E_WARNING,
        );

        try {
            parent::setUp();
        } finally {
            restore_error_handler();
        }

        $this->importCSVDataSet(__DIR__ . '/../Fixtures/BeUsers.csv');
        $this->setUpBackendUser(1);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['LANG'], $GLOBALS['TYPO3_REQUEST']);
        parent::tearDown();
    }

    /**
     * Through the service the manual names, its preflight included.
     */
    #[Test]
    public function theDecisionServiceIsAnsweredByTheRegisteredAdapter(): void
    {
        $this->insertModelAndConfiguration($this->saveProviderRecord());

        $result = $this->get(DecisionServiceInterface::class)->evaluate(new DecisionRequest(
            BuiltinDecisionProfileProvider::TASK_FULFILMENT,
            new DecisionSubject(task: 'Name the capital of France.', candidate: 'Paris.'),
            'third-party-judge',
        ));

        self::assertSame(self::ADAPTER_TYPE, $result->provider);
        self::assertSame('fixture-judge-1', $result->model);
        self::assertSame(3.0, $result->answer(BuiltinDecisionProfileProvider::TASK_FULFILMENT_QUESTION)->value);
    }

    #[Test]
    public function theModelTestOfTheBackendAsksTheRegisteredAdapter(): void
    {
        $request = (new ServerRequest('/ajax/nrllm/model/test', 'POST'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withParsedBody(['uid' => 1]);

        $GLOBALS['TYPO3_REQUEST'] = $request;
        $GLOBALS['LANG']          = $this->get(LanguageServiceFactory::class)->create('default');
        $this->insertModelAndConfiguration($this->saveProviderRecord());

        $response = $this->get(ModelTestController::class)->testModelAction($request);

        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertTrue($body['success'] ?? null, (string) $response->getBody());
        self::assertIsString($body['message'] ?? null);
        self::assertStringContainsString('0.75', $body['message']);
    }

    /**
     * FormEngine hands the items over as objects, a direct caller as arrays.
     *
     * @return iterable<string, array{bool}>
     */
    public static function itemShapes(): iterable
    {
        yield 'SelectItem objects, as FormEngine passes them' => [true];
        yield 'plain item arrays' => [false];
    }

    #[Test]
    #[DataProvider('itemShapes')]
    public function theProviderFormOffersTheRegisteredTypeOnce(bool $selectItems): void
    {
        self::assertIsArray($GLOBALS['TCA']);
        $config = ArrayUtility::getValueByPath($GLOBALS['TCA'], 'tx_nrllm_provider/columns/adapter_type/config');
        self::assertIsArray($config);
        self::assertIsArray($config['items']);
        $itemsProcFunc = $config['itemsProcFunc'] ?? null;
        self::assertIsString($itemsProcFunc);
        self::assertNotSame('', $itemsProcFunc);

        $items = [];
        foreach ($config['items'] as $item) {
            self::assertIsArray($item);
            $items[] = $selectItems ? SelectItem::fromTcaItemArray($item) : $item;
        }

        $params = ['items' => $items];
        GeneralUtility::callUserFunction($itemsProcFunc, $params, $this);
        GeneralUtility::callUserFunction($itemsProcFunc, $params, $this);

        self::assertIsArray($params);
        self::assertIsArray($params['items']);
        self::assertSame(
            [...array_column($config['items'], 'value'), self::ADAPTER_TYPE],
            array_map(
                static fn (mixed $item): mixed => is_array($item) || $item instanceof SelectItem ? $item['value'] : null,
                $params['items'],
            ),
        );
    }

    /**
     * A site hides a built-in type by removing its TCA item.
     */
    #[Test]
    public function aBuiltInTypeRemovedFromTheFormStaysRemoved(): void
    {
        $params = ['items' => [['label' => 'Ollama', 'value' => 'ollama']]];
        (new ProviderAdapterItems())->addItems($params);

        self::assertSame(['ollama', self::ADAPTER_TYPE], array_column($params['items'], 'value'));
    }

    /**
     * The compiler pass sets one constructor argument of the registry; the
     * autowired ones after it must survive (ADR-174).
     */
    #[Test]
    public function theRegistryKeepsTheSharedRetryCounter(): void
    {
        $registry = $this->get(ProviderAdapterRegistry::class);

        self::assertSame(FixtureDecisionProvider::class, $registry->getAdapterClass(self::ADAPTER_TYPE));
        self::assertSame(
            $this->get(ProviderRetryCounter::class),
            (new ReflectionProperty($registry, 'retryCounter'))->getValue($registry),
        );
    }

    #[Test]
    public function theSameTagRegistersTheAdapterForCallsPinnedToIt(): void
    {
        self::assertInstanceOf(
            FixtureDecisionProvider::class,
            $this->get(LlmServiceManager::class)->getProvider(self::ADAPTER_TYPE),
        );
    }

    private function saveProviderRecord(): int
    {
        $dataHandler          = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->BE_USER = $GLOBALS['BE_USER'];
        $dataHandler->start(
            ['tx_nrllm_provider' => ['NEW1' => [
                'pid'          => 0,
                'identifier'   => 'third-party',
                'name'         => 'Third party',
                'adapter_type' => self::ADAPTER_TYPE,
                'trust_zone'   => 'local',
                'is_active'    => 1,
            ]]],
            [],
        );
        $dataHandler->process_datamap();

        self::assertSame([], $dataHandler->errorLog);
        $uid = (int) ($dataHandler->substNEWwithIDs['NEW1'] ?? 0);
        $row = BackendUtility::getRecord('tx_nrllm_provider', $uid, 'adapter_type');
        self::assertSame(['adapter_type' => self::ADAPTER_TYPE], $row);

        return $uid;
    }

    private function insertModelAndConfiguration(int $providerUid): void
    {
        $pool = $this->getConnectionPool();
        $pool->getConnectionForTable('tx_nrllm_model')->insert('tx_nrllm_model', [
            'uid'          => 1,
            'pid'          => 0,
            'identifier'   => 'third-party-model',
            'name'         => 'Third-party model',
            'provider_uid' => $providerUid,
            'model_id'     => 'fixture-judge-1',
            'capabilities' => 'decision',
            'is_active'    => 1,
        ]);
        $pool->getConnectionForTable('tx_nrllm_configuration')->insert('tx_nrllm_configuration', [
            'uid'        => 1,
            'pid'        => 0,
            'identifier' => 'third-party-judge',
            'name'       => 'Third-party judge',
            'model_uid'  => 1,
            'is_active'  => 1,
        ]);
    }
}
