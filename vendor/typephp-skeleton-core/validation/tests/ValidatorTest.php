<?php

declare(strict_types=1);

namespace TypePhpSkeleton\Validation\Tests;

use PHPUnit\Framework\TestCase;
use TypePhpSkeleton\Validation\Arr;
use TypePhpSkeleton\Validation\Exception\ValidationException;
use TypePhpSkeleton\Validation\RuleRegistry;
use TypePhpSkeleton\Validation\Validator;

/**
 * 校验器（C4）：规则语义、跳过逻辑、错误文案、点号路径。
 */
final class ValidatorTest extends TestCase
{
    /** @param array<string, mixed> $data */
    private function ok(array $data, array $rules): array
    {
        return Validator::make($data, $rules)->validate();
    }

    private function fails(array $data, array $rules, string $field, string $needle): void
    {
        try {
            Validator::make($data, $rules)->validate();
            self::fail('expected ValidationException');
        } catch (ValidationException $e) {
            self::assertArrayHasKey($field, $e->errors());
            self::assertStringContainsString($needle, $e->first());
        }
    }

    public function testValidDataReturnsOnlyListedFields(): void
    {
        $out = $this->ok(
            ['name' => '张三', 'email' => 'a@b.com', 'extra' => 'x'],
            ['name' => 'required|string|max:10', 'email' => 'required|email']
        );

        self::assertSame(['name' => '张三', 'email' => 'a@b.com'], $out);
    }

    public function testRequiredRejectsEmptyButAcceptsZero(): void
    {
        self::assertSame(['n' => '0'], $this->ok(['n' => '0'], ['n' => 'required']));
        $this->fails(['n' => '   '], ['n' => 'required'], 'n', '不能为空');
        $this->fails([], ['n' => 'required'], 'n', '不能为空');
        $this->fails(['n' => []], ['n' => 'required'], 'n', '不能为空');
    }

    public function testNullableSkipsOtherRules(): void
    {
        $out = $this->ok(['age' => null], ['age' => 'nullable|integer|min:1']);

        self::assertSame(['age' => null], $out);
    }

    public function testSometimesSkipsAbsentField(): void
    {
        self::assertSame([], $this->ok([], ['age' => 'sometimes|integer']));
        $this->fails(['age' => 'x'], ['age' => 'sometimes|integer'], 'age', '整数');
    }

    public function testTypes(): void
    {
        self::assertSame(['s' => 'x'], $this->ok(['s' => 'x'], ['s' => 'string']));
        $this->fails(['s' => 1], ['s' => 'string'], 's', '字符串');

        self::assertSame(['i' => '12'], $this->ok(['i' => '12'], ['i' => 'integer']));
        $this->fails(['i' => '12.5'], ['i' => 'integer'], 'i', '整数');

        self::assertSame(['n' => '1.5'], $this->ok(['n' => '1.5'], ['n' => 'numeric']));
        $this->fails(['n' => 'abc'], ['n' => 'numeric'], 'n', '数字');

        self::assertSame(['b' => 'true'], $this->ok(['b' => 'true'], ['b' => 'boolean']));
        $this->fails(['b' => 2], ['b' => 'boolean'], 'b', '布尔');

        self::assertSame(['a' => [1]], $this->ok(['a' => [1]], ['a' => 'array']));
        $this->fails(['a' => 'x'], ['a' => 'array'], 'a', '数组');
    }

    public function testEmailAndUrl(): void
    {
        self::assertSame(['e' => 'a@b.com'], $this->ok(['e' => 'a@b.com'], ['e' => 'email']));
        $this->fails(['e' => 'a@'], ['e' => 'email'], 'e', '邮箱');

        self::assertSame(['u' => 'https://x.test/a'], $this->ok(['u' => 'https://x.test/a'], ['u' => 'url']));
        $this->fails(['u' => 'x.test'], ['u' => 'url'], 'u', 'URL');
    }

    public function testMinMaxAcrossStringNumberAndArray(): void
    {
        $this->fails(['s' => 'ab'], ['s' => 'min:3'], 's', '不能少于');
        self::assertSame(['s' => '中文'], $this->ok(['s' => '中文'], ['s' => 'min:2']));

        $this->fails(['n' => 2], ['n' => 'min:3'], 'n', '不能少于');
        $this->fails(['n' => 11], ['n' => 'max:10'], 'n', '不能多于');

        $this->fails(['a' => [1, 2]], ['a' => 'max:1'], 'a', '不能多于');
    }

    public function testBetween(): void
    {
        self::assertSame(['n' => 5], $this->ok(['n' => 5], ['n' => 'between:1,10']));
        $this->fails(['n' => 11], ['n' => 'between:1,10'], 'n', '之间');
    }

    public function testIn(): void
    {
        self::assertSame(['s' => 'draft'], $this->ok(['s' => 'draft'], ['s' => 'in:draft,published']));
        $this->fails(['s' => 'other'], ['s' => 'in:draft,published'], 's', '之一');
    }

    public function testRegexKeepsCommaInPattern(): void
    {
        self::assertSame(['code' => '1234'], $this->ok(['code' => '1234'], ['code' => 'regex:/^\d{3,4}$/']));
        $this->fails(['code' => '12'], ['code' => 'regex:/^\d{3,4}$/'], 'code', '格式');
    }

    public function testDate(): void
    {
        self::assertSame(['d' => '2026-12-02'], $this->ok(['d' => '2026-12-02'], ['d' => 'date']));
        $this->fails(['d' => 'not-a-date'], ['d' => 'date'], 'd', '日期');
    }

    public function testConfirmedAndSame(): void
    {
        self::assertSame(
            ['password' => 'secret'],
            $this->ok(['password' => 'secret', 'password_confirmation' => 'secret'], ['password' => 'confirmed'])
        );
        $this->fails(
            ['password' => 'secret', 'password_confirmation' => 'other'],
            ['password' => 'confirmed'],
            'password',
            '不一致'
        );

        self::assertSame(['a' => 'x'], $this->ok(['a' => 'x', 'b' => 'x'], ['a' => 'same:b']));
        $this->fails(['a' => 'x', 'b' => 'y'], ['a' => 'same:b'], 'a', '相同');
    }

    public function testSizeAndAlphaDash(): void
    {
        self::assertSame(['code' => 'abcdef'], $this->ok(['code' => 'abcdef'], ['code' => 'size:6']));
        $this->fails(['code' => 'abcde'], ['code' => 'size:6'], 'code', '长度');

        self::assertSame(['slug' => 'a-b_1'], $this->ok(['slug' => 'a-b_1'], ['slug' => 'alpha_dash']));
        $this->fails(['slug' => 'a b'], ['slug' => 'alpha_dash'], 'slug', '字母');
    }

    public function testCustomMessageAndAttribute(): void
    {
        try {
            Validator::make(
                ['email' => 'bad'],
                ['email' => 'required|email'],
                ['email.email' => '邮箱格式不对：:attribute'],
                ['email' => '登录邮箱']
            )->validate();
            self::fail('expected ValidationException');
        } catch (ValidationException $e) {
            self::assertSame('邮箱格式不对：登录邮箱', $e->first());
        }
    }

    public function testDotNotationReadsAndWritesBack(): void
    {
        $out = $this->ok(['user' => ['name' => '李四']], ['user.name' => 'required|string|min:2']);

        self::assertSame(['user' => ['name' => '李四']], $out);
        $this->fails(['user' => ['name' => '']], ['user.name' => 'required'], 'user.name', '不能为空');
    }

    public function testEveryErrorFieldHasOneMessage(): void
    {
        $errors = Validator::make(
            ['a' => '', 'b' => 'x'],
            ['a' => 'required|string', 'b' => 'integer']
        )->errors();

        self::assertSame(['a', 'b'], array_keys($errors));
        self::assertCount(1, $errors['a']);
    }

    public function testUnknownRuleIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        Validator::make(['a' => 1], ['a' => 'no_such_rule'])->validate();
    }

    public function testRegistryNamesMatchImplementedRules(): void
    {
        foreach (RuleRegistry::names() as $name) {
            self::assertNotNull(RuleRegistry::make($name), $name);
        }
        self::assertCount(18, RuleRegistry::names());
    }

    public function testArrHelpers(): void
    {
        self::assertTrue(Arr::has(['a' => ['b' => null]], 'a.b'));
        self::assertFalse(Arr::has(['a' => []], 'a.b'));
        self::assertSame(1, Arr::get(['a' => ['b' => 1]], 'a.b'));
        self::assertSame(['a' => ['b' => 2]], Arr::set(['a' => ['b' => 1]], 'a.b', 2));
    }
}
