<?php

declare(strict_types=1);

namespace Bolt\Discussion\Tests\Support;

use Bolt\Configuration\Config;
use Bolt\Discussion\Command\PurgeCommand;
use Bolt\Discussion\Controller\Api\DiscussionApiController;
use Bolt\Discussion\Controller\AssetController;
use Bolt\Discussion\Controller\Backend\DiscussionAdminController;
use Bolt\Discussion\Entity\DiscussionComment;
use Bolt\Discussion\Entity\DiscussionReaction;
use Bolt\Discussion\Enum\CommentStatus;
use Bolt\Discussion\EventListener\EmojiCollationListener;
use Bolt\Discussion\EventSubscriber\AssetInjectionSubscriber;
use Bolt\Discussion\Menu\DiscussionMenu;
use Bolt\Discussion\Service\DiscussionConfig;
use Bolt\Discussion\Service\DiscussionManager;
use Bolt\Discussion\Service\VisitorTokenProvider;
use Bolt\Discussion\Twig\DiscussionExtension;
use Bolt\Entity\User;
use Bolt\Entity\UserAuthToken;
use Bolt\Extension\ExtensionRegistry;
use Bolt\Utils\ThumbnailHelper;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Pagerfanta\Pagerfanta;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * The extension's own services, autowired by Symfony's container as in a Bolt project, on an
 * in-memory SQLite database. Only what Bolt and the framework provide is replaced by small
 * stand-ins.
 */
final readonly class TestApp
{
    public const SECRET = 'test-secret';
    private const USED_BY_TESTS = [
        AssetController::class,
        AssetInjectionSubscriber::class,
        DiscussionAdminController::class,
        DiscussionApiController::class,
        DiscussionConfig::class,
        DiscussionExtension::class,
        DiscussionManager::class,
        PurgeCommand::class,
        VisitorTokenProvider::class,
    ];

    public EntityManagerInterface $em;
    public RequestStack $requests;
    public RecordingLogger $logger;
    public QueryRecorder $queries;
    public RecordingCsrfTokenManager $csrf;
    public Environment $twig;
    public Translator $translator;
    private ContainerBuilder $container;
    private EventDispatcher $events;

    /**
     * @param array<string, mixed> $config the extension's configuration
     * @param array<string, mixed> $general Bolt's configuration, by path (`general/…`)
     * @param list<string> $granted what isGranted() answers with yes
     * @param string|null $databaseUrl instead of SQLite; the extension's tables are created anew there
     */
    public function __construct(
        array $config = [],
        array $general = [],
        ?User $user = null,
        array $granted = [],
        bool $debug = true,
        ?bool $strictRequirements = null,
        ?string $databaseUrl = null,
    ) {
        $root = \dirname(__DIR__, 2);

        $this->queries = new QueryRecorder();
        $this->em = $this->entityManager($root, $databaseUrl);
        $this->requests = new RequestStack();
        $this->logger = new RecordingLogger();
        $this->csrf = new RecordingCsrfTokenManager();
        $this->translator = $this->translator($root);
        if ($user !== null) {
            $this->save($user);
        }

        $urls = $this->urlGenerator($strictRequirements);
        $security = new TestSecurity($user, $granted);
        $this->twig = $this->twig($root, $urls);

        $container = new ContainerBuilder();
        $container->setParameter('kernel.secret', self::SECRET);
        $container->setParameter('kernel.debug', $debug);
        $container->setParameter('kernel.cache_dir', sys_get_temp_dir() . '/bolt-discussion-tests');
        $container->setParameter('kernel.default_locale', 'en');
        $container->setParameter('app_locales', 'en|cs');

        $services = [
            EntityManagerInterface::class => $this->em,
            ManagerRegistry::class => new TestRegistry($this->em),
            RequestStack::class => $this->requests,
            LoggerInterface::class => $this->logger,
            CsrfTokenManagerInterface::class => $this->csrf,
            TranslatorInterface::class => $this->translator,
            UrlGeneratorInterface::class => $urls,
            Security::class => $security,
            AuthorizationCheckerInterface::class => $security,
            RoleHierarchyInterface::class => new RoleHierarchy([
                'ROLE_ADMIN' => ['ROLE_CHIEF_EDITOR'],
                'ROLE_CHIEF_EDITOR' => ['ROLE_EDITOR'],
                'ROLE_EDITOR' => ['ROLE_USER'],
            ]),
            ThumbnailHelper::class => new ThumbnailHelper(),
            CacheItemPoolInterface::class => new ArrayAdapter(),
            ExtensionRegistry::class => new TestExtensionRegistry($config),
            Config::class => new TestBoltConfig($general),
            // What AbstractController fetches by name.
            ContainerInterface::class => new ControllerLocator([
                'router' => $urls,
                'twig' => $this->twig,
                'request_stack' => $this->requests,
                'security.authorization_checker' => $security,
                'security.csrf.token_manager' => $this->csrf,
            ]),
        ];
        foreach ($services as $id => $service) {
            $container->register($id, $service::class)->setSynthetic(true)->setPublic(true);
        }

        // As in the config/services_bolt.yaml that Bolt generates. The services are private there,
        // so classes that nobody uses as a service (value objects) are dropped.
        $loader = new PhpFileLoader($container, new FileLocator($root . '/src'));
        $loader->registerClasses(
            (new Definition())->setAutowired(true)->setAutoconfigured(true),
            'Bolt\\Discussion\\',
            $root . '/src/*',
            $root . '/src/{Entity,Exception}'
        );
        $container->removeDefinition(DiscussionMenu::class);
        foreach (self::USED_BY_TESTS as $class) {
            if ($container->hasDefinition($class)) {
                $container->getDefinition($class)->setPublic(true);
            }
        }

        $subscribers = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            if (is_subclass_of((string) $definition->getClass(), EventSubscriberInterface::class)) {
                $definition->setPublic(true);
                $subscribers[] = $id;
            }
        }

        $container->compile(true);
        foreach ($services as $id => $service) {
            $container->set($id, $service);
        }
        $this->container = $container;

        $this->events = new EventDispatcher();
        foreach ($subscribers as $id) {
            $subscriber = $container->get($id);
            if ($subscriber instanceof EventSubscriberInterface) {
                $this->events->addSubscriber($subscriber);
            }
        }
    }

    /**
     * An empty database other than SQLite for the tests that care, or null.
     */
    public static function databaseUrl(): ?string
    {
        $url = getenv('TEST_DATABASE_URL');

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public function get(string $class): object
    {
        $service = $this->container->get($class);

        return $service instanceof $class ? $service : throw new RuntimeException('No service ' . $class);
    }

    public function api(): DiscussionApiController
    {
        return $this->get(DiscussionApiController::class);
    }

    public function save(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
    }

    public function comment(
        string $body,
        string $reference = 'demo',
        ?DiscussionComment $parent = null,
        CommentStatus $status = CommentStatus::Published,
        string $author = 'Alice',
    ): DiscussionComment {
        $comment = (new DiscussionComment())
            ->setReference($reference)
            ->setParent($parent)
            ->setAuthorName($author)
            ->setBody($body)
            ->setStatus($status);
        $this->save($comment);

        return $comment;
    }

    /**
     * @param list<string> $roles
     */
    public static function user(string $name, ?string $avatar = null, array $roles = []): User
    {
        $user = new User();
        $user->setUsername($name);
        $user->setDisplayName(ucfirst($name));
        $user->setEmail($name . '@example.org');
        $user->setPassword('x');
        $user->setAvatar($avatar);
        $user->setRoles($roles);

        return $user;
    }

    /**
     * Makes $request the current one, as the kernel does while a controller runs.
     */
    public function enter(Request $request): Request
    {
        while ($this->requests->pop() !== null) {
            // Leave the previous request.
        }
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->requests->push($request);

        return $request;
    }

    /**
     * The response after all the extension's subscribers have seen it.
     */
    public function respond(HttpKernelInterface $kernel, Request $request, Response $response): Response
    {
        $event = new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);
        $this->events->dispatch($event, KernelEvents::RESPONSE);

        return $event->getResponse();
    }

    /**
     * A POST with a JSON body to the API, with a valid CSRF token.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $cookies
     * @param array<string, string> $headers
     */
    public function post(string $url, array $body, string $ip = '203.0.113.5', array $cookies = [], array $headers = []): Request
    {
        $request = Request::create($url, 'POST', cookies: $cookies, server: [
            'REMOTE_ADDR' => $ip,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode($body + ['_token' => RecordingCsrfTokenManager::TOKEN], JSON_THROW_ON_ERROR));
        $request->headers->add($headers);

        return $this->enter($request);
    }

    private function entityManager(string $root, ?string $databaseUrl): EntityManagerInterface
    {
        $config = ORMSetup::createAttributeMetadataConfig([
            $root . '/src/Entity',
            $root . '/vendor/bolt/core/src/Entity',
        ], true);
        $config->setProxyDir(sys_get_temp_dir());
        $config->setProxyNamespace('BoltDiscussionTestProxies');
        $config->setMiddlewares([new Middleware($this->queries)]);

        $connection = DriverManager::getConnection($databaseUrl === null ? [
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ] : (new DsnParser())->parse($databaseUrl) + [
            'charset' => 'utf8mb4',
            // The default of MariaDB before 11.5 and of MySQL 5.7.
            'defaultTableOptions' => [
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_general_ci',
            ],
        ], $config);
        $events = new EventManager();
        $events->addEventListener(Events::loadClassMetadata, new EmojiCollationListener());
        $em = new EntityManager($connection, $config, $events);

        $tables = array_map($em->getClassMetadata(...), [User::class, UserAuthToken::class, DiscussionComment::class, DiscussionReaction::class]);
        $schema = new SchemaTool($em);
        if ($databaseUrl === null) {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        } else {
            $schema->dropSchema($tables);
        }
        $schema->createSchema($tables);

        return $em;
    }

    private function urlGenerator(?bool $strictRequirements): UrlGenerator
    {
        $loader = new AttributeRouteControllerLoader();
        $routes = new RouteCollection();
        foreach ([DiscussionApiController::class, AssetController::class, DiscussionAdminController::class] as $controller) {
            $routes->addCollection($loader->load($controller));
        }
        $generator = new UrlGenerator($routes, new RequestContext());
        $generator->setStrictRequirements($strictRequirements);

        return $generator;
    }

    private function translator(string $root): Translator
    {
        $translator = new Translator('en');
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('yaml', new YamlFileLoader());
        foreach (['en', 'cs', 'de', 'nl', 'pl'] as $locale) {
            $translator->addResource('yaml', $root . '/translations/bolt_discussion.' . $locale . '.yaml', $locale, 'bolt_discussion');
        }

        return $translator;
    }

    private function twig(string $root, UrlGenerator $urls): Environment
    {
        $loader = new FilesystemLoader();
        $loader->addPath($root . '/templates', 'bolt-discussion');
        $loader->addPath(__DIR__ . '/templates', 'bolt');
        $twig = new Environment($loader, [
            'strict_variables' => true,
        ]);
        $twig->addExtension(new TranslationExtension($this->translator));
        $twig->addFunction(new TwigFunction('path', $urls->generate(...)));
        $twig->addFunction(new TwigFunction('csrf_token', fn (string $id): string => $this->csrf->getToken($id)->getValue()));
        // Bolt's `pager()`: enough to see on which page the list is.
        $twig->addFunction(new TwigFunction('pager', static fn (Pagerfanta $records, string $template, string $class): string => sprintf(
            '[page %d of %d]',
            $records->getCurrentPage(),
            $records->getNbPages()
        )));

        return $twig;
    }
}
