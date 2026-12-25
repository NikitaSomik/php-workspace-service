<?php

declare(strict_types=1);

namespace App\Tests\Application\Auth;

use App\Fixtures\Auth\UserFactory;
use App\Tests\ApiTestCase;
use App\Tests\Support\RefusedUserNames;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class ProfileControllerTest extends ApiTestCase
{
    #[Test]
    public function meWhenUnauthenticatedShouldReturn401(): void
    {
        $this->get($this->route('api_profile_me'));

        self::assertResponseStatusCodeSame(401);
    }

    #[Test]
    public function meWhenAuthenticatedShouldReturnCurrentUser(): void
    {
        $user = UserFactory::createOne();
        $this->actingAs($user);

        $response = $this->get($this->route('api_profile_me'));
        $data = $this->jsonData($response);
        $attributes = $data['attributes'];

        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('id', $data);
        self::assertSame($user->getName(), $attributes['name']);
        self::assertSame($user->getEmail(), $attributes['email']);
        self::assertArrayHasKey('created_at', $attributes);
    }

    #[Test]
    public function renameShouldChangeTheName(): void
    {
        $this->actingAs(UserFactory::createOne(['name' => 'Anna Müller']));

        $response = $this->put($this->route('api_profile_rename'), ['name' => '  Anna Sørensen  ']);

        self::assertResponseIsSuccessful();
        self::assertSame('Anna Sørensen', $this->jsonAttributes($response)['name']);
        self::assertSame('Anna Sørensen', $this->nameInProfile());
    }

    #[Test]
    #[TestWith(['4'], 'a digit')]
    #[TestWith(["क्\u{200D}ष"], 'a joiner a script needs')]
    #[TestWith(["Zoë O'Brien-Smith"], 'punctuation inside')]
    public function renameShouldAcceptAName(string $name): void
    {
        $this->actingAs(UserFactory::createOne());

        $response = $this->put($this->route('api_profile_rename'), ['name' => $name]);

        self::assertResponseIsSuccessful();
        self::assertSame($name, $this->jsonAttributes($response)['name']);
    }

    #[Test]
    public function renameWithoutANameShouldReturn422(): void
    {
        $this->actingAs(UserFactory::createOne());

        $response = $this->put($this->route('api_profile_rename'), ['nickname' => 'Anna']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['/name'], $this->errorPointers($response));
    }

    #[Test]
    #[DataProviderExternal(RefusedUserNames::class, 'all')]
    public function renameWhenTheNameIsRefusedShouldReturn422AndKeepTheName(string $name): void
    {
        $this->actingAs(UserFactory::createOne(['name' => 'Anna Müller']));

        $response = $this->put($this->route('api_profile_rename'), ['name' => $name]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['/name'], $this->errorPointers($response));
        self::assertSame('Anna Müller', $this->nameInProfile());
    }

    #[Test]
    public function renameWhenUnauthenticatedShouldReturn401(): void
    {
        $this->put($this->route('api_profile_rename'), ['name' => 'Anna Müller']);

        self::assertResponseStatusCodeSame(401);
    }

    private function nameInProfile(): string
    {
        return $this->jsonAttributes($this->get($this->route('api_profile_me')))['name'];
    }
}
