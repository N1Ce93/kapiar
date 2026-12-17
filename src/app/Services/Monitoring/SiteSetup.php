<?php

namespace App\Services\Monitoring;

use App\Models\MonitoredSite;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\CssSelector\CssSelectorConverter;
use Throwable;

class SiteSetup
{
    public function __construct(
        private readonly SiteProbeService $probe,
        private readonly ArticleDiscoveryService $discovery,
        private readonly ArticleTextExtractor $extractor,
    ) {}

    /** Validate the exact settings to preview or save, without making any network requests. */
    public function settings(string $address, array $input): array
    {
        $data = Validator::make($input, [
            'name' => ['nullable', 'string', 'max:255'],
            'source_type' => ['required', 'in:html,rss'],
            'feed_url' => ['required_if:source_type,rss', 'prohibited_unless:source_type,rss', 'nullable', 'string', 'max:255'],
            'listing_url' => ['required_if:source_type,html', 'prohibited_unless:source_type,html', 'nullable', 'string', 'max:255'],
            'content_selector' => ['nullable', 'string', 'max:1000'],
            'article_url_pattern' => ['prohibited_unless:source_type,html', 'nullable', 'string', 'max:1000'],
        ], [
            'source_type.required' => 'Оберіть тип джерела: RSS або HTML.',
            'source_type.in' => 'Оберіть тип джерела: RSS або HTML.',
            'feed_url.required_if' => 'Вкажіть адресу RSS-стрічки.',
            'listing_url.required_if' => 'Вкажіть адресу списку статей.',
            'feed_url.prohibited_unless' => 'Адреса RSS-стрічки доступна лише для RSS.',
            'listing_url.prohibited_unless' => 'Адреса списку статей доступна лише для HTML.',
            'article_url_pattern.prohibited_unless' => 'Шаблон URL статей можна використовувати лише для HTML.',
            'string' => 'Введіть текстове значення.',
            'max' => 'Максимальна довжина поля :attribute — :max символів.',
        ])->validate();

        $field = $data['source_type'] === 'rss' ? 'feed_url' : 'listing_url';
        if (! SiteHttp::validUrl($data[$field]) || ! filter_var($data[$field], FILTER_VALIDATE_URL)) {
            throw ValidationException::withMessages([$field => 'Вкажіть повну публічну адресу джерела з http:// або https://.']);
        }
        $selector = $data['content_selector'] ?? null;
        if ($selector !== null) {
            try {
                (new CssSelectorConverter)->toXPath($selector);
            } catch (Throwable) {
                throw ValidationException::withMessages(['content_selector' => 'Некоректний CSS-селектор тексту статті.']);
            }
        }
        $pattern = $data['article_url_pattern'] ?? null;
        if ($pattern !== null && ! $this->probe->isValidArticleUrlPattern($pattern)) {
            throw ValidationException::withMessages(['article_url_pattern' => 'Некоректний регулярний вираз. Приклад: ~^/news/[0-9]+$~u']);
        }

        return [
            'base_url' => $address,
            'name' => $data['name'] ?? UrlHelper::host($address),
            'source_type' => $data['source_type'],
            'feed_url' => $data['feed_url'] ?? null,
            'listing_url' => $data['listing_url'] ?? null,
            'content_selector' => $selector,
            'article_url_pattern' => $pattern,
        ];
    }

    public function detect(string $address): array
    {
        $result = $this->probe->probe($address);
        if (! $result['source_type']) {
            throw ValidationException::withMessages(['address' => 'Не знайдено RSS або списку статей. Вкажіть іншу адресу або налаштуйте джерело вручну.']);
        }

        return $this->settings($address, $this->probe->sourceAttributes($result));
    }

    public function preview(array $settings): array
    {
        $items = $this->discovery->preview(new MonitoredSite($settings));
        if (! $items) {
            throw ValidationException::withMessages(['address' => 'Статей не знайдено. Перевірте адресу джерела та шаблон URL.']);
        }

        $first = $items[0];
        try {
            $article = $this->extractor->extract($first['url'], $settings['content_selector']);
        } catch (Throwable) {
            $article = null;
        }
        $items[0]['title'] ??= $article['title'] ?? null;

        return [
            'settings' => $settings,
            'count' => count($items),
            'articles' => array_map(static fn ($item) => [
                'url' => $item['url'],
                'title' => Str::limit($item['title'] ?? $item['url'], 160),
            ], array_slice($items, 0, 5)),
            'text' => Str::limit($article['text'] ?? $first['excerpt'] ?? '', 650),
            'excerpt_only' => $article === null,
            'selector_fallback' => $settings['content_selector'] !== null && $article && ! ($article['selector_matched'] ?? false),
        ];
    }
}
