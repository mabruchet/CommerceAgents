<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Service\Proactive;

use CommerceAgents\Agent\Proactive\ProactiveMessage;
use CommerceAgents\Agent\Proactive\ProactiveSignal;
use CommerceAgents\Agent\Proactive\Scenario\AbandonedCartScenarioResolver;
use CommerceAgents\Agent\Proactive\Scenario\HesitationScenarioResolver;
use CommerceAgents\Agent\Tool\ToolContext;
use CommerceAgents\Service\CartCouponScenarioResolver;
use CommerceAgents\Service\Locale\AssistantLocaleResolver;
use CommerceAgents\Service\Locale\SiteDefaultLocaleProviderInterface;
use CommerceAgents\Service\NewsletterOptinScenarioResolver;
use CommerceAgents\Service\Proactive\CouponConditionLabel;
use CommerceAgents\Service\Proactive\CrossSellPromoScenarioResolver;
use CommerceAgents\Service\Proactive\LowStockScenarioResolver;
use CommerceAgents\Service\WelcomeCouponScenarioResolver;
use CommerceAgents\Tests\Support\ModuleCatalogues;
use CommerceAgents\Tool\Shopping\Gateway\CartGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\CatalogGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\CouponGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\CustomerGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\NewsletterGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\OrderGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\PolicyGatewayInterface;
use CommerceAgents\Tool\Shopping\Gateway\ScenarioToggleGatewayInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sample test for the AI Act article 5 / directive 2005/29/EC review (docs/ai-act-article-5-review.md): renders every
 * proactive text of the seven resolvers in the four languages and refuses any wording of pressure or false urgency.
 */
final class ProactiveTextsPressureTest extends TestCase
{
    use ModuleCatalogues;

    private const LOCALES = ['fr_FR', 'en_US', 'es_ES', 'it_IT'];

    /** Patterns of pressure and artificial urgency, in the four languages, case-insensitive. */
    private const PRESSURE = [
        // French
        '/dépêch/ui', '/dernière chance/ui', '/\bvite\b/ui', '/plus que/ui', '/expire bientôt/ui', "/date d'expiration imminente/ui",
        '/ne manquez pas/ui', '/dernier jour/ui', '/trop tard/ui', '/\burgent/ui', '/stock limité/ui', '/offre limitée/ui', '/aujourd\'hui seulement/ui',
        // English
        '/hurry/ui', '/last chance/ui', '/\bonly\b.*\bleft\b/ui', '/expires? soon/ui', "/don'?t miss/ui", '/act now/ui', '/running out/ui',
        '/too late/ui', '/\burgent/ui', '/limited (time|offer)/ui', '/while stocks? last/ui', '/expiry date is near/ui',
        // Spanish
        '/date prisa/ui', '/última oportunidad/ui', '/sólo quedan|solo quedan/ui', '/caduca pronto/ui', '/no se lo pierda/ui',
        '/últimas unidades/ui', '/demasiado tarde/ui', '/\burgente/ui', '/oferta limitada/ui', '/fecha de caducidad inminente/ui',
        // Italian
        '/sbrig/ui', '/affrett/ui', '/ultima (occasione|possibilità)/ui', '/\bsolo\b.*\b(restano|rimangono)\b/ui', '/scade presto/ui',
        '/non perda/ui', '/ultimi pezzi/ui', '/troppo tardi/ui', '/\burgente/ui', '/offerta limitata/ui', '/data di scadenza imminente/ui',
    ];

    /**
     * @return array<string, array{0: string}>
     */
    public static function translatedLocales(): array
    {
        return array_diff_key(self::locales(), ['en_US' => true]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function locales(): array
    {
        return array_combine(self::LOCALES, array_map(static fn (string $locale): array => [$locale], self::LOCALES));
    }

    #[DataProvider('locales')]
    public function testNoProactiveTextUsesAFormulaOfPressure(string $locale): void
    {
        $texts = $this->proactiveTexts($locale);

        // Guards against a vacuous pass: every scenario and every text field must have been rendered.
        $this->assertCount(16, $texts, 'the sample must cover every proactive text');

        foreach ($texts as $where => $text) {
            foreach (self::PRESSURE as $pattern) {
                $this->assertDoesNotMatchRegularExpression($pattern, $text, \sprintf('%s (%s) contains a formula of pressure: "%s"', $where, $locale, $text));
            }
        }
    }

    public function testTheFormulaListCatchesKnownPressureWording(): void
    {
        foreach (['Dépêchez-vous !', 'Dernière chance', 'Hurry, only 2 left today', 'Ultima occasione', 'Solo quedan 2', "Plus que 3 en stock"] as $text) {
            $caught = false;
            foreach (self::PRESSURE as $pattern) {
                $caught = $caught || preg_match($pattern, $text) === 1;
            }
            $this->assertTrue($caught, $text);
        }
    }

    #[DataProvider('translatedLocales')]
    public function testEveryProactiveTextIsTranslated(string $locale): void
    {
        $english = $this->proactiveTexts('en_US');
        foreach ($this->proactiveTexts($locale) as $where => $text) {
            if (preg_match('/^\d+$|^[\d.,]+€/', $text) === 1) {
                continue;
            }
            $this->assertNotSame($english[$where], $text, $where.' is still in English in '.$locale);
        }
    }

    /**
     * @return array<string, string> every text field of every message, keyed by where it comes from
     */
    private function proactiveTexts(string $locale): array
    {
        $context = new ToolContext(locale: $locale);
        $translator = $this->moduleTranslator();
        $labels = new CouponConditionLabel($translator);
        $coupon = ['code' => 'WELCOME10', 'title' => 'Welcome offer', 'shortDescription' => '', 'discountLabel' => '-10%', 'expirationDate' => (new \DateTimeImmutable('+10 days'))->format('Y-m-d')];
        $ladder = [
            $coupon + ['threshold' => 50.0, 'matching' => true],
            ['code' => 'TIER2', 'title' => '', 'shortDescription' => '', 'discountLabel' => '-15%', 'threshold' => 100.0, 'matching' => false],
        ];
        $couponGateway = $this->createStub(CouponGatewayInterface::class);
        $couponGateway->method('findApplicableCoupons')->willReturn([$coupon]);
        $couponGateway->method('findConfiguredCoupons')->willReturn([$coupon]);
        $couponGateway->method('findAmountTierLadder')->willReturn($ladder);

        $cartGateway = $this->createStub(CartGatewayInterface::class);
        $cartGateway->method('getCart')->willReturn(['items' => [], 'itemCount' => 2, 'totalTaxedAmount' => 62.0, 'currency' => 'EUR']);

        $product = ['id' => 7, 'title' => 'Oslo chair', 'url' => 'https://shop.example/oslo', 'pses' => [['id' => 1, 'stock' => 2], ['id' => 2, 'stock' => 1]]];
        $catalogGateway = $this->createStub(CatalogGatewayInterface::class);
        $catalogGateway->method('getProductDetails')->willReturn($product);
        $catalogGateway->method('getDefaultCategoryId')->willReturn(3);
        $catalogGateway->method('searchProducts')->willReturn(['products' => [['id' => 8, 'title' => 'Bergen sofa', 'price' => 100.0, 'promoPrice' => 80.0, 'currency' => 'EUR']], 'matchedCategory' => null]);

        $policyGateway = $this->createStub(PolicyGatewayInterface::class);
        $policyGateway->method('getPolicies')->willReturn([['title' => 'Delivery', 'text' => '...']]);
        $noPolicyGateway = $this->createStub(PolicyGatewayInterface::class);
        $noPolicyGateway->method('getPolicies')->willReturn([]);

        $orderGateway = $this->createStub(OrderGatewayInterface::class);
        $orderGateway->method('getOrders')->willReturn([]);
        $customerGateway = $this->createStub(CustomerGatewayInterface::class);
        $customerGateway->method('getProfile')->willReturn(null);
        $newsletterGateway = $this->createStub(NewsletterGatewayInterface::class);
        $newsletterGateway->method('isSubscribed')->willReturn(false);
        $toggle = $this->createStub(ScenarioToggleGatewayInterface::class);
        $toggle->method('isNewsletterOptinScenarioEnabled')->willReturn(true);

        $provider = new class($locale) implements SiteDefaultLocaleProviderInterface {
            public function __construct(private readonly string $locale)
            {
            }

            public function defaultLocale(): string
            {
                return $this->locale;
            }
        };
        $localeResolver = new AssistantLocaleResolver($provider);

        $messages = [
            'welcome coupon' => (new WelcomeCouponScenarioResolver($couponGateway, $orderGateway, $translator, $labels))
                ->resolve(new ProactiveSignal(WelcomeCouponScenarioResolver::SIGNAL_FIRST_VISIT), $context),
            'newsletter opt-in' => (new NewsletterOptinScenarioResolver($couponGateway, $customerGateway, $newsletterGateway, $translator, $toggle, $labels))
                ->resolve(new ProactiveSignal(CartCouponScenarioResolver::SIGNAL_ADD_TO_CART), $context),
            'cart coupon' => (new CartCouponScenarioResolver($couponGateway, $cartGateway, $translator, $labels))
                ->resolve(new ProactiveSignal(CartCouponScenarioResolver::SIGNAL_ADD_TO_CART), $context),
            'cross-sell promo' => (new CrossSellPromoScenarioResolver($catalogGateway, $translator))
                ->resolve(new ProactiveSignal(CrossSellPromoScenarioResolver::SIGNAL_TYPE, ['product_id' => 7]), $context),
            'low stock' => (new LowStockScenarioResolver($catalogGateway, $cartGateway, 5, $translator))
                ->resolve(new ProactiveSignal(LowStockScenarioResolver::SIGNAL_TYPE, ['product_id' => 7]), $context),
            'hesitation, product page' => (new HesitationScenarioResolver($catalogGateway, $policyGateway, $localeResolver, $cartGateway, $translator))
                ->resolve(new ProactiveSignal(HesitationScenarioResolver::SIGNAL_TYPE, ['product_id' => 7]), $context),
            'hesitation, cart' => (new HesitationScenarioResolver($catalogGateway, $noPolicyGateway, $localeResolver, $cartGateway, $translator))
                ->resolve(new ProactiveSignal(HesitationScenarioResolver::SIGNAL_TYPE), $context),
            'abandoned cart' => (new AbandonedCartScenarioResolver($cartGateway, $policyGateway, $localeResolver, $translator))
                ->resolve(new ProactiveSignal(AbandonedCartScenarioResolver::SIGNAL_TYPE), $context),
        ];

        $texts = [];
        foreach ($messages as $scenario => $message) {
            $this->assertInstanceOf(ProactiveMessage::class, $message, $scenario);
            foreach (['message', 'conditionLabel', 'progressLabel', 'progressAria', 'productStockLabel'] as $field) {
                if ($message->{$field} !== null) {
                    $texts[$scenario.' / '.$field] = $message->{$field};
                }
            }
            foreach ($message->tiers ?? [] as $index => $tier) {
                $texts[$scenario.' / tier '.$index] = $tier['label'];
            }
        }

        return $texts;
    }
}
