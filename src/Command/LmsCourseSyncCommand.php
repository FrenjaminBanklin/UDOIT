<?php

namespace App\Command;

use App\Entity\Account;
use App\Entity\Course;
use App\Entity\CourseUser;
use App\Entity\Institution;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use Faker;

use App\Lms\Canvas\CanvasApi;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Psr\Log\LoggerInterface;

#[AsCommand(
    name: 'lms:course-sync',
    description: 'Synchronizes course records from the LMS.'
)]
class LmsCourseSyncCommand extends Command
{
    private EntityManagerInterface $entityManager;
    private LoggerInterface $explicitDebugChannelLogger;

    public function __construct(
        EntityManagerInterface $entityManager,
        LoggerInterface $explicitDebugChannelLogger,
    )
    {
        parent::__construct();
        $this->entityManager = $entityManager;
        $this->explicitDebugChannelLogger = $explicitDebugChannelLogger;
    }

    public function getAccountInfo($accountId, $apiDomain, $apiToken, $logger)
    {
        $url = "accounts/{$accountId}";
        $canvasApi = new CanvasApi($apiDomain, $apiToken, $logger);
        $response = $canvasApi->apiGet($url);

        if (!$response || !empty($response->getErrors())) {
            return null;
        }

        return $response->getContent();
    }

    public function getSubAccounts($accountId, $apiDomain, $apiToken, $logger)
    {
        $url = "accounts/{$accountId}/sub_accounts?recursive=true";
        $canvasApi = new CanvasApi($apiDomain, $apiToken, $logger);
        $response = $canvasApi->apiGet($url);

        if (!$response || !empty($response->getErrors())) {
            return null;
        }

        return $response->getContent();
    }

    protected function sortSubAccounts($a, $b)
    {
        return ($a['id'] > $b['id']) ? 1 : -1;
    }

    #[Autowire(service: 'monolog.logger.explicit_debug_channel')]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->explicitDebugChannelLogger->debug('DO THE THINGS');

        // TODO: use an env variable for this containing a long-lived API token
        $userRepo = $this->entityManager->getRepository(User::class);
        $user1 = $userRepo->findOneBy(['id'=>1]);
        $apiToken = $user1->getApiKey();

        $this->explicitDebugChannelLogger->debug('USING API KEY: '.$apiToken);

        // TODO: this may be too naive, take institution id as input and just default to the first one?
        $institutionRepo = $this->entityManager->getRepository(Institution::class);
        $institution = $institutionRepo->findOneBy(['id' => 1]);

        $institutionDomain = $institution->getLmsDomain();
        $institutionRootAccountId = $institution->getLmsAccountId();

        $lmsAccounts = [];
        // $allAccounts = $lms->getAccountInfo($user1, $institution->getId());
        $topAcct = $this->getAccountInfo($institutionRootAccountId, $institutionDomain, $apiToken, $this->explicitDebugChannelLogger);
        $lmsAccounts[$institutionRootAccountId] = [
            'id' => $topAcct['id'],
            'name' => $topAcct['name'],
            'parentId' => $topAcct['parent_account_id'],
        ];

        $subaccounts = $this->getSubAccounts($institutionRootAccountId, $institutionDomain, $apiToken, $this->explicitDebugChannelLogger);
        usort($subaccounts, [$this, 'sortSubAccounts']);
        foreach ($subaccounts as $sub) {
            $lmsAccounts[$sub['id']] = [
                'id' => $sub['id'],
                'name' => $sub['name'],
                'parentId' => $sub['parent_account_id'],
            ];
        }

        $accounts = [];
        $accountRepo = $this->entityManager->getRepository(Account::class);
        foreach ($lmsAccounts as $acc) {
            $udoitAccount = $accountRepo->findOneBy(['institution' => $institution, 'lms_id' => $acc['id']]);
            // update
            if ( $udoitAccount !== null)
            {
                $udoitAccount->setTitle($acc['name']);
                $udoitAccount->setParentLmsId($acc['parentId']);
            }
            // create
            else
            {
                $udoitAccount = new Account();
                $udoitAccount->setInstitution($institution);
                $udoitAccount->setLmsId($acc['id']);
                $udoitAccount->setParentLmsId($acc['parentId']);
                $udoitAccount->setTitle($acc['name']);
            }
            $this->entityManager->persist($udoitAccount);
            $this->entityManager->flush();
            $accounts[] = $udoitAccount;
        }

        $this->explicitDebugChannelLogger->debug(print_r($accounts));

        /*
        $faker = Faker\Factory::create();

        $output->writeln(['Creating fake data']);

        $now = new \DateTime();
        
        $institutionRepo = $this->entityManager->getRepository(Institution::class);
        $institution = $institutionRepo->findOneBy(['id' => 1]);

        // 1000 user records
        // realistically there will be orders of magnitude more but this should be fine as a benchmark
        $users = [];
        $output->write(['Creating 1000 User records... ']);
        for ($u = 0; $u < 1000; $u++)
        {
            // unintelligent but LMS user IDs appear to start in the hundred thousands, this'll do
            $uid = 100000 + $u;
            $fakePersonName = $faker->firstName().' '.$faker->lastName();

            $user = new User();
            $user->setInstitution($institution);
            $user->setUserIdentifier('https://canvas.instructure.com||'.$uid);
            $user->setName($fakePersonName);
            $user->setLmsUserId($uid);
            $user->setCreated($now);
            // this should allow nulls if we're going to start using this for everyone, not just people who use the app
            // probably need to add that to the latest migration
            $user->setLastLogin($now);
            $this->entityManager->persist($user);
            $this->entityManager->flush();
            $users[] = $user;
        }
        $output->write(['Done'], true);
        
        // 800 accounts
        // this represents the root account, sub-accounts of that, and sub-accounts of those sub-accounts
        // the actual number is probably much higher but this should be fine as a benchmark
        $output->write(['Creating 800 Account records... ']);
        $accounts = [];
        for ($a = 0; $a < 800; $a++)
        {
            $account = new Account();
            $account->setId($a+1);
            $account->setTitle($faker->jobTitle().' '.$faker->companySuffix().' '.$faker->randomDigit());
            $this->entityManager->persist($account);
            $this->entityManager->flush();
            $accounts[] = $account;
        }
        $output->write(['Done'], true);

        // 11 thousand courses
        // could be a way higher number, this should hopefully suffice as a stress test
        $output->writeln(['Adding 11,000 Course records...']);
        for($c = 0; $c < 11000; $c++)
        {
            if ( ! (($c + 1) % 1000) ) { $output->writeln(['Processed '.($c + 1)]); }
            $account = $faker->randomElement($accounts);

            $course = new Course();
            $course->setInstitution($institution);
            $course->setAccount($account);
            $course->setLmsCourseId(100000 + $c);
            $course->setTitle($faker->catchPhrase());
            $course->setActive(true);
            $course->setDirty(true);
            $course->setLmsTermId(1);
            $this->entityManager->persist($course);
            $this->entityManager->flush();

            $addAnotherUser = true;
            $addedUsers = [];
            while($addAnotherUser)
            {
                $user = $faker->randomElement($users);
                if ( ! in_array($user, $addedUsers))
                {
                    $courseUser = new CourseUser();
                    $courseUser->setCourse($course);
                    $courseUser->setUser($user);
                    $courseUser->setLmsUserId($user->getLmsUserId());
                    $courseUser->setDisplayName($user->getName());
                    $courseUser->setFetchedAt($now);
                    $this->entityManager->persist($courseUser);
                    $this->entityManager->flush();

                    $addedUsers[] = $user;
                    // 10% chance of an additional instructor for this course
                    $addAnotherUser = $faker->boolean(10);
                }
                $addAnotherUser = false;
            }
        }
        $output->writeln(['Done']);

        $output->writeln(['All done!']);
        */
        return Command::SUCCESS;
    }
}