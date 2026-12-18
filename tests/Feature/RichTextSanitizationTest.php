<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Blog\Models\Post;
use Modules\Ecommerce\Models\Product;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Post and product content is rendered with dangerouslySetInnerHTML, so it must
 * never carry scripts, event handlers or javascript: URLs.
 */
class RichTextSanitizationTest extends TestCase
{
    use RefreshDatabase;

    private const PAYLOAD = '<p>Hello <img src="x" onerror="alert(document.cookie)"></p>'
        .'<a href="javascript:alert(1)">click</a><script>alert(1)</script>'
        .'<iframe src="https://evil.example"></iframe>';

    private function assertSafe(?string $html): void
    {
        $this->assertStringNotContainsStringIgnoringCase('onerror', $html);
        $this->assertStringNotContainsStringIgnoringCase('javascript:', $html);
        $this->assertStringNotContainsStringIgnoringCase('<script', $html);
        $this->assertStringNotContainsStringIgnoringCase('<iframe', $html);
        $this->assertStringContainsString('Hello', $html);
    }

    #[Test]
    public function post_content_is_sanitized_when_saved(): void
    {
        $post = Post::factory()->create(['content' => self::PAYLOAD]);

        $this->assertSafe(DB::table('posts')->where('id', $post->id)->value('content'));
        $this->assertSafe($post->fresh()->content);
    }

    #[Test]
    public function post_content_saved_before_the_fix_is_sanitized_when_read(): void
    {
        $post = Post::factory()->create(['content' => '<p>placeholder</p>']);
        DB::table('posts')->where('id', $post->id)->update(['content' => self::PAYLOAD]);

        $this->assertSafe($post->fresh()->content);
        $this->assertSafe($post->fresh()->toArray()['content']);
    }

    #[Test]
    public function product_content_is_sanitized_when_saved_and_read(): void
    {
        $product = Product::create([
            'name' => 'Headphones',
            'price' => 99,
            'user_id' => User::factory()->create()->id,
            'content' => self::PAYLOAD,
        ]);
        $this->assertSafe(DB::table('products')->where('id', $product->id)->value('content'));

        DB::table('products')->where('id', $product->id)->update(['content' => self::PAYLOAD]);
        $this->assertSafe(Product::find($product->id)->content);
    }

    #[Test]
    public function editor_formatting_is_preserved(): void
    {
        $html = '<h2>Title</h2><p><strong>b</strong> <em>i</em> <s>s</s> <u>u</u> <mark>m</mark> <code>c</code></p>'
            .'<ul><li>one</li></ul><blockquote>quote</blockquote>'
            .'<pre><code class="language-php">echo 1;</code></pre>'
            .'<a href="https://example.com" target="_blank">link</a>'
            .'<img src="https://cdn.example.com/a.png" alt="alt" width="300" height="200" />';

        $content = Post::factory()->create(['content' => $html])->fresh()->content;

        foreach (['<h2>', '<strong>', '<em>', '<s>', '<u>', '<mark>', '<ul>', '<blockquote>',
            'class="language-php"', 'href="https://example.com"', 'target="_blank"',
            'src="https://cdn.example.com/a.png"', 'width="300"'] as $fragment) {
            $this->assertStringContainsString($fragment, $content);
        }
    }

    #[Test]
    public function long_content_is_not_truncated(): void
    {
        $html = '<p>'.str_repeat('word ', 10000).'end</p>';

        $content = Post::factory()->create(['content' => $html])->fresh()->content;

        $this->assertStringEndsWith('end</p>', $content);
    }
}
