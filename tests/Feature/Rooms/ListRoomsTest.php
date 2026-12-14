<?php

namespace Tests\Feature\Rooms;

use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ListRoomsTest extends TestCase
{
    use RefreshDatabase;

    private function list(string $query = '')
    {
        return $this->withToken($this->tokenFor(User::factory()->create()))->getJson('/api/rooms'.$query);
    }

    public function test_signed_out_visitors_cannot_see_rooms(): void
    {
        Room::factory()->create();

        $this->getJson('/api/rooms')->assertUnauthorized();
    }

    public function test_rooms_are_listed_newest_first(): void
    {
        $this->travel(-2)->days();
        Room::factory()->create(['name' => 'Oldest']);
        $this->travelBack();
        $this->travel(-1)->days();
        Room::factory()->create(['name' => 'Middle']);
        $this->travelBack();
        Room::factory()->create(['name' => 'Newest']);

        $this->assertSame(['Newest', 'Middle', 'Oldest'], $this->list()->assertOk()->json('data.*.name'));
    }

    public function test_rooms_created_in_the_same_second_are_paged_without_gaps_or_repeats(): void
    {
        $this->freezeSecond();
        $created = Room::factory()->count(15)->create()->pluck('id')->sort()->values()->all();

        $firstPage = $this->list()->json('data.*.id');
        $secondPage = $this->freshClient()->list('?page=2')->json('data.*.id');

        $seen = array_merge($firstPage, $secondPage);
        $this->assertCount(15, array_unique($seen));
        $this->assertEqualsCanonicalizing($created, $seen);
        $this->assertSame(array_reverse($created), $seen, 'Ties are broken by newest id first.');
    }

    public function test_pages_hold_ten_rooms_and_meta_describes_the_whole_list(): void
    {
        Room::factory()->count(21)->create();

        $this->list()->assertOk()->assertJsonCount(10, 'data')
            ->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 10, 'total' => 21, 'last_page' => 3]);

        $this->list('?page=3')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 3);
    }

    public function test_a_page_past_the_end_is_empty_not_an_error(): void
    {
        Room::factory()->count(3)->create();

        $this->list('?page=5')->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 1);
    }

    public function test_nonsense_page_numbers_fall_back_to_the_first_page(): void
    {
        Room::factory()->count(3)->create();

        foreach (['?page=abc', '?page=-4', '?page=0'] as $query) {
            $this->freshClient()->list($query)->assertOk()
                ->assertJsonCount(3, 'data')
                ->assertJsonPath('meta.current_page', 1);
        }
    }

    public function test_no_rooms_yet_returns_an_empty_first_page(): void
    {
        $this->list()->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 10, 'total' => 0, 'last_page' => 1]);
    }

    public function test_each_room_exposes_only_its_public_fields(): void
    {
        Room::factory()->create(['name' => 'Lobby', 'description' => null]);

        $room = $this->list()->json('data.0');

        $this->assertEqualsCanonicalizing(['id', 'name', 'description', 'created_at'], array_keys($room));
        $this->assertSame('Lobby', $room['name']);
        $this->assertNull($room['description']);
    }
}
