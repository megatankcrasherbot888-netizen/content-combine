<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthAndProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register_and_update_timezone(): void
    {
        $response = $this->post('/register', [
            'name' => 'Тест Пользователь',
            'email' => 'newuser@example.com',
            'timezone' => 'Europe/Moscow',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ]);

        $response->assertRedirect('/profile');
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'email' => 'newuser@example.com',
            'timezone' => 'Europe/Moscow',
        ]);

        $updateResponse = $this->put('/profile', [
            'name' => 'Обновлённое Имя',
            'timezone' => 'Asia/Novosibirsk',
        ]);

        $updateResponse->assertRedirect('/profile');
        $this->assertDatabaseHas('users', [
            'email' => 'newuser@example.com',
            'name' => 'Обновлённое Имя',
            'timezone' => 'Asia/Novosibirsk',
        ]);
    }

    public function test_user_can_login_and_logout(): void
    {
        $user = User::create([
            'name' => 'Демо',
            'email' => 'login@example.com',
            'timezone' => 'Asia/Yekaterinburg',
            'password' => Hash::make('password123'),
        ]);

        $this->post('/login', [
            'email' => 'login@example.com',
            'password' => 'password123',
        ])->assertRedirect('/profile');

        $this->assertAuthenticatedAs($user);

        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }
}
