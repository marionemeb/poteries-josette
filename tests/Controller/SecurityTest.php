<?php

namespace App\Tests\Controller;

use App\Entity\Product;
use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use App\Tests\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Login form and back-office access. The admin pages are only smoke-tested
 * (they render for an admin, and are closed to anonymous visitors).
 */
class SecurityTest extends DatabaseWebTestCase
{
    private const EMAIL = 'josette@poterie-josette.com';
    private const PASSWORD = 'terre-cuite-42';

    /** EasyAdmin CRUD path of each back-office section. */
    private const ADMIN_SECTIONS = ['product', 'event', 'recipe', 'blog', 'blog-type', 'recipe-category'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->purge(ResetPasswordRequest::class);
        $this->purge(User::class);

        $user = (new User())
            ->setEmail(self::EMAIL)
            ->setRoles(['ROLE_ADMIN'])
            ->setPassword(password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
        $this->persist($user);
    }

    public function testAdminRedirectsAnonymousVisitorToLogin(): void
    {
        $this->client->request('GET', '/admin');

        $this->assertResponseRedirects('/login');
    }

    public function testLoginPageLoads(): void
    {
        $this->client->request('GET', '/login');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('input[name="_csrf_token"]');
        // Screen readers announce each field by its label, not its placeholder.
        $this->assertSelectorExists('label[for="inputEmail"]');
        $this->assertSelectorExists('label[for="inputPassword"]');
    }

    public function testWrongPasswordShowsErrorAndKeepsEmail(): void
    {
        $this->login(self::EMAIL, 'mauvais');

        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->assertSelectorExists('.alert-danger');
        $this->assertInputValueSame('email', self::EMAIL);
    }

    public function testUnknownEmailIsRejected(): void
    {
        $this->login('personne@example.com', self::PASSWORD);

        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->assertSelectorExists('.alert-danger');
    }

    public function testInvalidCsrfTokenIsRejected(): void
    {
        $this->client->request('POST', '/login', [
            'email' => self::EMAIL,
            'password' => self::PASSWORD,
            '_csrf_token' => 'faux',
        ]);

        $this->assertResponseRedirects('/login');
        $this->client->request('GET', '/admin');
        $this->assertResponseRedirects('/login');
    }

    public function testLoginRedirectsToHomeThenOpensAdmin(): void
    {
        $this->login(self::EMAIL, self::PASSWORD);

        $this->assertResponseRedirects('/');
        $this->client->followRedirects();
        $this->client->request('GET', '/admin');
        $this->assertResponseIsSuccessful();
        $this->assertStringStartsWith('/admin', parse_url($this->client->getRequest()->getUri(), PHP_URL_PATH));
    }

    public function testLoginReturnsToRequestedAdminPage(): void
    {
        $this->client->request('GET', '/admin');
        $this->client->followRedirect();
        $this->login(self::EMAIL, self::PASSWORD);

        $this->assertResponseRedirects('http://localhost/admin');
    }

    public function testLogoutEndsSession(): void
    {
        $this->login(self::EMAIL, self::PASSWORD);
        $this->client->request('GET', '/logout');
        $this->client->request('GET', '/admin');

        $this->assertResponseRedirects('/login');
    }

    /**
     * @dataProvider adminSections
     */
    public function testAdminListAndNewFormRender(string $section): void
    {
        $this->login(self::EMAIL, self::PASSWORD);

        $this->client->request('GET', '/admin/'.$section);
        $this->assertResponseIsSuccessful();

        $this->client->request('GET', '/admin/'.$section.'/new');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('form');
    }

    public function adminSections(): iterable
    {
        foreach (self::ADMIN_SECTIONS as $section) {
            yield $section => [$section];
        }
    }

    public function testAdminCreatesProductWithImage(): void
    {
        $this->purge(Product::class);
        $this->login(self::EMAIL, self::PASSWORD);

        // 1x1 transparent PNG (GD isn't installed in the PHP image).
        $image = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($image, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

        $crawler = $this->client->request('GET', '/admin/product/new');
        $form = $crawler->filter('form[name="Product"]')->form([
            'Product[title]' => 'Bol à thé',
            'Product[description]' => 'Grès émaillé.',
        ]);
        $form['Product[imageFile][file]']->upload($image);
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $product = $this->entityManager->getRepository(Product::class)->findOneBy(['title' => 'Bol à thé']);
        $this->assertNotNull($product);
        $this->assertNotNull($product->getName());
        $uploaded = static::getContainer()->getParameter('product_images').'/'.$product->getName();
        $this->assertFileExists($uploaded);

        $this->client->request('GET', '/articles');
        $this->assertSelectorTextContains('body', 'Bol à thé');

        // delete_on_remove: removing the product also deletes its picture.
        $this->entityManager->remove($this->entityManager->getRepository(Product::class)->find($product->getId()));
        $this->entityManager->flush();
        $this->assertFileDoesNotExist($uploaded);
    }

    public function testAdminEditsProduct(): void
    {
        $this->purge(Product::class);
        $product = (new Product())->setTitle('Vase')->setUpdatedAt(new \DateTime());
        $this->persist($product);
        $this->login(self::EMAIL, self::PASSWORD);

        $crawler = $this->client->request('GET', '/admin/product/'.$product->getId().'/edit');
        $this->assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="Product"]')->form([
            'Product[title]' => 'Grand vase',
        ]));
        $this->assertResponseRedirects();

        $this->entityManager->clear();
        $this->assertSame('Grand vase', $this->entityManager->getRepository(Product::class)->find($product->getId())->getTitle());
    }

    public function testForgotPasswordPageLoads(): void
    {
        $this->client->request('GET', '/reset-password');

        $this->assertResponseIsSuccessful();
    }

    public function testForgotPasswordSendsEmail(): void
    {
        $crawler = $this->client->request('GET', '/reset-password');
        $this->client->submit($crawler->filter('form')->form([
            'reset_password_request_form[email]' => self::EMAIL,
        ]));

        $this->assertResponseRedirects('/reset-password/check-email');
        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertEmailHeaderSame($email, 'Subject', 'Réinitialisation de votre mot de passe');
        $this->assertEmailHtmlBodyContains($email, 'réinitialiser mon mot de passe');
    }

    public function testResetPasswordThenLoginWithNewPassword(): void
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
        $token = static::getContainer()->get('symfonycasts.reset_password.helper')->generateResetToken($user)->getToken();

        // The token URL stores the token in session and redirects to the form.
        $this->client->request('GET', '/reset-password/reset/'.$token);
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('form')->form([
            'change_password_form[plainPassword][first]' => 'nouveau-mot-de-passe',
            'change_password_form[plainPassword][second]' => 'nouveau-mot-de-passe',
        ]));
        $this->assertResponseRedirects('/');

        $this->login(self::EMAIL, self::PASSWORD);
        $this->assertResponseRedirects('/login');

        $this->login(self::EMAIL, 'nouveau-mot-de-passe');
        $this->assertResponseRedirects('/');
    }

    public function testLoggedInNonAdminCannotOpenTheBackOffice(): void
    {
        $visitor = (new User())->setEmail('visiteur@example.com')->setRoles([]);
        $visitor->setPassword('unused');
        $this->persist($visitor);
        $this->client->loginUser($visitor);

        $this->client->request('GET', '/admin');

        $this->assertResponseStatusCodeSame(403);
    }

    public function testForgotPasswordDoesNotRevealUnknownEmails(): void
    {
        $crawler = $this->client->request('GET', '/reset-password');
        $this->client->submit($crawler->filter('form')->form([
            'reset_password_request_form[email]' => 'personne@example.com',
        ]));

        // Same answer as for a real account, but nothing is sent.
        $this->assertResponseRedirects('/reset-password/check-email');
        $this->assertEmailCount(0);
    }

    public function testSecondRequestTooSoonIsExplainedInFrench(): void
    {
        foreach ([1, 2] as $attempt) {
            $crawler = $this->client->request('GET', '/reset-password');
            $this->client->submit($crawler->filter('form')->form([
                'reset_password_request_form[email]' => self::EMAIL,
            ]));
        }

        $this->assertResponseRedirects('/reset-password');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-danger', 'Un e-mail vient déjà de vous être envoyé.');
    }

    public function testInvalidResetLinkSendsBackToTheRequestForm(): void
    {
        $this->client->request('GET', '/reset-password/reset/lien-invente');
        $this->client->followRedirect();

        $this->assertResponseRedirects('/reset-password');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.alert-danger', 'Ce lien n’est pas valable ou a déjà servi.');
    }

    public function testResetLinkWorksOnlyOnce(): void
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
        $token = static::getContainer()->get('symfonycasts.reset_password.helper')->generateResetToken($user)->getToken();

        $this->client->request('GET', '/reset-password/reset/'.$token);
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('form')->form([
            'change_password_form[plainPassword][first]' => 'nouveau-mot-de-passe',
            'change_password_form[plainPassword][second]' => 'nouveau-mot-de-passe',
        ]));
        $this->assertResponseRedirects('/');

        $this->client->request('GET', '/reset-password/reset/'.$token);
        $this->client->followRedirect();
        $this->assertResponseRedirects('/reset-password');
    }

    public function testTooShortNewPasswordIsRefused(): void
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
        $token = static::getContainer()->get('symfonycasts.reset_password.helper')->generateResetToken($user)->getToken();

        $this->client->request('GET', '/reset-password/reset/'.$token);
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('form')->form([
            'change_password_form[plainPassword][first]' => 'poterie1',
            'change_password_form[plainPassword][second]' => 'poterie1',
        ]));

        $this->assertSelectorTextContains('body', 'Votre mot de passe doit faire au moins 12 caractères.');
        $this->login(self::EMAIL, self::PASSWORD);
        $this->assertResponseRedirects('/');
    }

    public function testMismatchedNewPasswordsAreRefused(): void
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
        $token = static::getContainer()->get('symfonycasts.reset_password.helper')->generateResetToken($user)->getToken();

        $this->client->request('GET', '/reset-password/reset/'.$token);
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('form')->form([
            'change_password_form[plainPassword][first]' => 'nouveau-mot-de-passe',
            'change_password_form[plainPassword][second]' => 'autre-mot-de-passe',
        ]));

        // The form comes back instead of saving: the old password still works.
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('input[name="change_password_form[plainPassword][first]"]');
        $this->assertSelectorTextContains('body', 'Les deux mots de passe ne sont pas identiques.');
        $this->login(self::EMAIL, self::PASSWORD);
        $this->assertResponseRedirects('/');
    }

    private function login(string $email, string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/login', [
            'email' => $email,
            'password' => $password,
            '_csrf_token' => $token,
        ]);
    }
}
