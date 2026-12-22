<?php

namespace Tests\Feature;

use App\Models\EventoAgenda;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AgendaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->withoutVite();
    }

    #[DataProvider('perfis')]
    public function test_todos_perfis_acessam_menu_e_gerenciam_eventos_proprios(string $perfil, bool $gerenciaComuns): void
    {
        $user = $this->usuario($perfil);
        $this->actingAs($user);
        $this->blade('<x-sidebar-menu />')->assertSee(route('agenda.index'), false)->assertSee('Agenda');
        $pagina = $this->get(route('agenda.index', ['mes' => '2026-11']))->assertOk()->assertViewIs('agenda.index');
        if ($gerenciaComuns) {
            $pagina->assertSee('id="evento-visibilidade"', false);
        } else {
            $pagina->assertDontSee('id="evento-visibilidade"', false);
        }

        $this->post(route('agenda.eventos.store'), $this->dados())
            ->assertRedirect(route('agenda.index', ['mes' => '2026-11']))->assertSessionHasNoErrors();
        $evento = EventoAgenda::sole();
        $this->assertEquals($user->id, $evento->user_id);
        $this->assertFalse($evento->compartilhado);

        $this->put(route('agenda.eventos.update', $evento), $this->dados(['titulo' => 'Evento atualizado']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Evento atualizado', $evento->fresh()->titulo);
        $this->delete(route('agenda.eventos.destroy', $evento))->assertRedirect()->assertSessionHas('success');
        $this->assertModelMissing($evento);
    }

    #[DataProvider('perfis')]
    public function test_permissoes_para_criar_e_gerenciar_eventos_comuns(string $perfil, bool $gerenciaComuns): void
    {
        $autor = $this->usuario(User::TIPO_GESTOR);
        $comum = $this->evento($autor, ['compartilhado' => true, 'titulo' => 'Reunião da escola']);
        $this->actingAs($this->usuario($perfil));
        $this->get(route('agenda.index', ['mes' => '2026-11']))->assertOk()
            ->assertSee('Reunião da escola')
            ->assertViewHas('dadosEventos', fn ($dados) => $dados[$comum->id]['pode_editar'] === $gerenciaComuns);

        if ($gerenciaComuns) {
            $this->post(route('agenda.eventos.store'), $this->dados(['compartilhado' => 1]))
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->put(route('agenda.eventos.update', $comum), $this->dados(['compartilhado' => 1, 'titulo' => 'Reunião alterada']))
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('Reunião alterada', $comum->fresh()->titulo);
            $this->assertEquals($autor->id, $comum->fresh()->user_id);
            $this->delete(route('agenda.eventos.destroy', $comum))->assertRedirect();
            $this->assertModelMissing($comum);
        } else {
            $this->post(route('agenda.eventos.store'), $this->dados(['compartilhado' => 1]))->assertForbidden();
            $this->put(route('agenda.eventos.update', $comum), $this->dados(['compartilhado' => 1]))->assertForbidden();
            $this->delete(route('agenda.eventos.destroy', $comum))->assertForbidden();
            $this->assertSame('Reunião da escola', $comum->fresh()->titulo);
            $this->assertDatabaseCount('eventos_agenda', 1);
        }
    }

    #[DataProvider('nomesPerfis')]
    public function test_eventos_pessoais_de_terceiros_sao_privados_inclusive_para_gestao(string $perfil): void
    {
        $autor = $this->usuario(User::TIPO_PROFESSOR);
        $privado = $this->evento($autor, ['titulo' => 'Evento pessoal confidencial', 'descricao' => 'Descrição confidencial']);
        $this->actingAs($this->usuario($perfil));

        $this->get(route('agenda.index', ['mes' => '2026-11']))->assertOk()
            ->assertDontSee('Evento pessoal confidencial')->assertDontSee('Descrição confidencial')
            ->assertViewHas('dadosEventos', fn ($dados) => ! $dados->has($privado->id));
        $this->put(route('agenda.eventos.update', $privado), $this->dados())->assertForbidden();
        $this->delete(route('agenda.eventos.destroy', $privado))->assertForbidden();
        $this->assertSame('Evento pessoal confidencial', $privado->fresh()->titulo);
    }

    public static function perfis(): array
    {
        return [
            'administrador' => [User::TIPO_ADMINISTRADOR, true],
            'gestor' => [User::TIPO_GESTOR, true],
            'secretaria' => [User::TIPO_SECRETARIA, true],
            'pedagogo' => [User::TIPO_PEDAGOGO, true],
            'coordenador' => [User::TIPO_COORDENADOR, true],
            'professor' => [User::TIPO_PROFESSOR, false],
            'educacao especial' => [User::TIPO_PROF_ESPECIAL, false],
            'estudo orientado' => [User::TIPO_PROF_ESTUDO_ORIENTADO, false],
        ];
    }

    public static function nomesPerfis(): array
    {
        return array_map(fn (array $perfil) => [$perfil[0]], self::perfis());
    }

    public function test_reconhece_cargo_atribuido_por_role_e_tipo_sem_role(): void
    {
        $user = User::factory()->create(['tipo_usuario' => User::TIPO_PROFESSOR]);
        $user->assignRole(User::TIPO_COORDENADOR);
        $this->actingAs($user)->post(route('agenda.eventos.store'), $this->dados(['compartilhado' => 1]))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs(User::factory()->create(['tipo_usuario' => User::TIPO_PEDAGOGO]))
            ->post(route('agenda.eventos.store'), $this->dados(['compartilhado' => 1]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('eventos_agenda', 2);
    }

    public function test_evento_comum_aparece_para_novos_usuarios_sem_duplicar_registros(): void
    {
        $this->actingAs($this->usuario(User::TIPO_GESTOR))
            ->post(route('agenda.eventos.store'), $this->dados(['compartilhado' => 1]))->assertRedirect();
        $this->actingAs($this->usuario(User::TIPO_PROFESSOR))
            ->get(route('agenda.index', ['mes' => '2026-11']))->assertOk()->assertSee('Planejar atividades');
        $this->assertDatabaseCount('eventos_agenda', 1);
    }

    public function test_nao_permite_injetar_autor_nem_tornar_evento_comum_pessoal_de_terceiro(): void
    {
        $autor = $this->usuario(User::TIPO_GESTOR);
        $gestor = $this->usuario(User::TIPO_ADMINISTRADOR);
        $comum = $this->evento($autor, ['compartilhado' => true]);
        $this->actingAs($gestor);

        $this->put(route('agenda.eventos.update', $comum), $this->dados(['compartilhado' => 0]))->assertForbidden();
        $this->put(route('agenda.eventos.update', $comum), $this->dados(['compartilhado' => 1, 'user_id' => $gestor->id]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals($autor->id, $comum->fresh()->user_id);
        $this->assertTrue($comum->fresh()->compartilhado);

        $this->post(route('agenda.eventos.store'), $this->dados(['user_id' => $autor->id]))->assertRedirect();
        $this->assertEquals($gestor->id, EventoAgenda::latest('id')->firstOrFail()->user_id);
    }

    public function test_professor_nao_converte_evento_pessoal_em_comum(): void
    {
        $user = $this->usuario(User::TIPO_PROFESSOR);
        $evento = $this->evento($user);
        $this->actingAs($user)->put(route('agenda.eventos.update', $evento), $this->dados(['compartilhado' => 1]))->assertForbidden();
        $this->assertFalse($evento->fresh()->compartilhado);
    }

    #[DataProvider('meses')]
    public function test_calendario_mostra_semanas_completas_e_ano_bissexto(string $mes, int $quantidade, string $primeiro, string $ultimo): void
    {
        $this->actingAs($this->usuario(User::TIPO_PROFESSOR))
            ->get(route('agenda.index', ['mes' => $mes]))->assertOk()
            ->assertViewHas('eventosPorDia', fn ($dias) => count($dias) === $quantidade
                && array_key_first($dias) === $primeiro && array_key_last($dias) === $ultimo)
            ->assertSee('Adicionar evento em '.date('d/m/Y', strtotime($primeiro)));
    }

    public static function meses(): array
    {
        return [
            ['2026-02', 28, '2026-02-01', '2026-02-28'],
            ['2028-02', 35, '2028-01-30', '2028-03-04'],
            ['2026-08', 42, '2026-07-26', '2026-09-05'],
        ];
    }

    public function test_eventos_multiplos_dias_e_fim_exclusivo_sao_exibidos_nos_dias_corretos(): void
    {
        $user = $this->usuario(User::TIPO_PROFESSOR);
        $evento = $this->evento($user, ['inicio' => '2026-11-30 00:00', 'fim' => '2026-12-03 00:00', 'dia_inteiro' => true]);
        $noturno = $this->evento($user, ['inicio' => '2026-11-30 23:00', 'fim' => '2026-12-01 00:00']);
        $this->evento($user, ['titulo' => 'Fora do intervalo', 'inicio' => '2027-01-01 08:00', 'fim' => '2027-01-01 09:00']);

        $this->actingAs($user)->get(route('agenda.index', ['mes' => '2026-11']))->assertOk()
            ->assertDontSee('Fora do intervalo')
            ->assertViewHas('eventosPorDia', fn ($dias) => $dias['2026-11-30']->contains($evento)
                && $dias['2026-12-01']->contains($evento) && $dias['2026-12-02']->contains($evento)
                && ! $dias['2026-12-03']->contains($evento) && ! $dias['2026-12-01']->contains($noturno));
    }

    public function test_salva_dia_inteiro_e_evento_que_atravessa_meia_noite(): void
    {
        $this->actingAs($this->usuario(User::TIPO_PROFESSOR));
        $this->post(route('agenda.eventos.store'), $this->dados([
            'dia_inteiro' => true, 'data_inicio' => '2026-11-30', 'data_fim' => '2026-12-02',
            'hora_inicio' => '', 'hora_fim' => '',
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $evento = EventoAgenda::sole();
        $this->assertSame('2026-11-30 00:00', $evento->inicio->format('Y-m-d H:i'));
        $this->assertSame('2026-12-03 00:00', $evento->fim->format('Y-m-d H:i'));

        $this->post(route('agenda.eventos.store'), $this->dados([
            'data_inicio' => '2026-11-30', 'data_fim' => '2026-12-01', 'hora_inicio' => '23:00', 'hora_fim' => '01:00',
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('eventos_agenda', 2);
    }

    #[DataProvider('dadosInvalidos')]
    public function test_valida_dados_no_servidor(array $alteracoes, array $campos): void
    {
        $this->actingAs($this->usuario(User::TIPO_GESTOR))->post(route('agenda.eventos.store'), $this->dados($alteracoes))
            ->assertRedirect()->assertSessionHasErrors($campos);
        $this->assertDatabaseCount('eventos_agenda', 0);
    }

    public static function dadosInvalidos(): array
    {
        return [
            [['titulo' => ' '], ['titulo']],
            [['titulo' => str_repeat('a', 256), 'descricao' => str_repeat('a', 5001), 'local' => str_repeat('a', 256)], ['titulo', 'descricao', 'local']],
            [['data_inicio' => '2026-02-30'], ['data_inicio']],
            [['data_inicio' => 'errada'], ['data_inicio']],
            [['data_fim' => '2026-11-01'], ['data_fim']],
            [['hora_fim' => '08:00'], ['hora_fim']],
            [['hora_inicio' => '25:00'], ['hora_inicio']],
            [['dia_inteiro' => 'talvez', 'compartilhado' => 'talvez'], ['dia_inteiro', 'compartilhado']],
            [['titulo' => ['Título'], 'data_inicio' => ['2026-11-28']], ['titulo', 'data_inicio']],
        ];
    }

    public function test_preserva_dados_e_reabre_formulario_apos_erro(): void
    {
        $this->actingAs($this->usuario(User::TIPO_PROFESSOR));
        $dados = $this->dados(['hora_fim' => '07:00', 'evento_id' => '']);
        $this->post(route('agenda.eventos.store'), $dados)
            ->assertRedirect(route('agenda.index', ['mes' => '2026-11']))
            ->assertSessionHasErrors('hora_fim')->assertSessionHasInput('titulo', 'Planejar atividades');
        $this->withCookie(config('session.cookie'), session()->getId())
            ->get(route('agenda.index', ['mes' => '2026-11']))->assertOk()
            ->assertSee('O término deve ser posterior ao início do evento.')
            ->assertSee('style="display: block;"', false);
    }

    public function test_escapa_conteudo_do_evento_na_view(): void
    {
        $user = $this->usuario(User::TIPO_PROFESSOR);
        $titulo = '<img src=x onerror=alert(1)>';
        $this->evento($user, ['titulo' => $titulo]);
        $this->actingAs($user)->get(route('agenda.index', ['mes' => '2026-11']))->assertOk()
            ->assertSee($titulo)->assertDontSee($titulo, false);
    }

    public function test_mes_invalido_e_evento_inexistente(): void
    {
        $this->actingAs($this->usuario(User::TIPO_PROFESSOR));
        $this->getJson(route('agenda.index', ['mes' => '2026-13']))->assertUnprocessable()->assertJsonValidationErrors('mes');
        $this->put(route('agenda.eventos.update', 999), $this->dados())->assertNotFound();
        $this->delete(route('agenda.eventos.destroy', 999))->assertNotFound();
    }

    public function test_visitante_precisa_autenticar(): void
    {
        $this->get(route('agenda.index'))->assertRedirect(route('login'));
        $this->post(route('agenda.eventos.store'), $this->dados())->assertRedirect(route('login'));
        $this->put(route('agenda.eventos.update', 1), $this->dados())->assertRedirect(route('login'));
        $this->delete(route('agenda.eventos.destroy', 1))->assertRedirect(route('login'));
    }

    private function usuario(string $perfil): User
    {
        $user = User::factory()->create(['tipo_usuario' => $perfil]);
        $user->assignRole($perfil);

        return $user;
    }

    private function evento(User $user, array $alteracoes = []): EventoAgenda
    {
        $evento = new EventoAgenda(array_replace([
            'titulo' => 'Evento existente', 'inicio' => '2026-11-28 08:00', 'fim' => '2026-11-28 09:00',
            'dia_inteiro' => false, 'compartilhado' => false,
        ], $alteracoes));
        $evento->user()->associate($user);
        $evento->save();

        return $evento;
    }

    private function dados(array $alteracoes = []): array
    {
        return array_replace([
            'titulo' => 'Planejar atividades', 'descricao' => 'Preparar conteúdo das aulas.', 'local' => 'Sala dos professores',
            'data_inicio' => '2026-11-28', 'data_fim' => '2026-11-28',
            'hora_inicio' => '08:00', 'hora_fim' => '09:00', 'dia_inteiro' => 0, 'compartilhado' => 0,
        ], $alteracoes);
    }
}
