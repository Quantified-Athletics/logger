<?php

namespace App\Console\Commands;

use App\ExerciseLibrary\ExerciseLibraryPullService;
use App\Models\User;
use Illuminate\Console\Command;

class MintExerciseLibraryReadToken extends Command
{
    /**
     * @var string
     */
    protected $signature = 'exercise-library:read-token {email : The user the token belongs to}';

    /**
     * @var string
     */
    protected $description = 'Mint a token that can only read the exercise library, and print it once';

    public function handle(): int
    {
        $user = User::query()->where('email', $this->argument('email'))->first();

        if ($user === null) {
            $this->error('No user has that email.');

            return self::FAILURE;
        }

        $token = $user->createToken('exercise-library-read', [ExerciseLibraryPullService::READ_ABILITY]);

        $this->info('Token for reading the exercise library. It is shown once; store it now:');
        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }
}
