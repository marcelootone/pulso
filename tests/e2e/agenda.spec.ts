import { expect, test, type Browser, type Page } from '@playwright/test';

async function entrar(page: Page, email: string) {
    await page.goto('/agenda?mes=2026-11');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill('password');
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/agenda\?mes=2026-11$/);
    await expect(page.getByRole('heading', { name: 'Novembro de 2026' })).toBeVisible();
}

async function outraSessao(browser: Browser, email: string) {
    const context = await browser.newContext({ baseURL: test.info().project.use.baseURL as string });
    const page = await context.newPage();
    await entrar(page, email);

    return { context, page };
}

test('professor cria, edita e exclui evento pessoal clicando no calendário', async ({ page }) => {
    const erros: string[] = [];
    page.on('pageerror', erro => erros.push(erro.message));
    await entrar(page, 'professor@example.com');
    await expect(page.getByRole('navigation', { name: 'Menu principal' }).getByRole('link', { name: 'Agenda', exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Adicionar evento em 15/11/2026', exact: true }).click();
    const modal = page.getByRole('dialog');
    await expect(modal).toBeVisible();
    await expect(modal.locator('#evento-visibilidade')).toHaveCount(0);
    await expect(modal.locator('#evento-data-inicio')).toHaveValue('2026-11-15');
    await modal.locator('#evento-titulo').fill('Agenda E2E pessoal');
    await modal.locator('#evento-local').fill('Sala dos professores');
    await modal.locator('#evento-descricao').fill('Preparar atividades da semana.');
    await modal.getByRole('button', { name: 'Salvar evento', exact: true }).click();
    await expect(page.getByText('Evento criado com sucesso!', { exact: true })).toBeVisible();

    await page.getByRole('button', { name: 'Editar evento Agenda E2E pessoal', exact: true }).click();
    await expect(modal.locator('#evento-local')).toHaveValue('Sala dos professores');
    await modal.locator('#evento-titulo').fill('Agenda E2E pessoal alterada');
    await modal.getByRole('button', { name: 'Salvar evento', exact: true }).click();
    await expect(page.getByText('Evento atualizado com sucesso!', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Editar evento Agenda E2E pessoal alterada', exact: true }).click();
    await modal.getByRole('button', { name: 'Excluir', exact: true }).click();
    await expect(modal.getByText('Excluir este evento? Esta ação não pode ser desfeita.')).toBeVisible();
    await modal.getByRole('button', { name: 'Confirmar exclusão', exact: true }).click();
    await expect(page.getByText('Evento excluído com sucesso!', { exact: true })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Editar evento Agenda E2E pessoal alterada', exact: true })).toHaveCount(0);
    expect(erros).toEqual([]);
});

test('coordenador publica evento comum, professor consulta e outro gestor gerencia', async ({ page, browser }) => {
    await entrar(page, 'coordenador@example.com');
    await page.getByRole('button', { name: 'Adicionar evento em 29/11/2026', exact: true }).click();
    const modal = page.getByRole('dialog');
    await modal.locator('#evento-titulo').fill('Agenda E2E comum');
    await modal.locator('#evento-visibilidade').selectOption('true');
    await modal.getByLabel('Dia inteiro', { exact: true }).check();
    await modal.locator('#evento-data-fim').fill('2026-12-02');
    await modal.getByRole('button', { name: 'Salvar evento', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Editar evento Agenda E2E comum', exact: true })).toHaveCount(4);

    const professor = await outraSessao(browser, 'professor@example.com');
    const gestor = await outraSessao(browser, 'gestor@example.com');
    try {
        await professor.page.getByRole('button', { name: 'Ver evento Agenda E2E comum', exact: true }).first().click();
        const detalhes = professor.page.getByRole('dialog');
        await expect(detalhes).toBeVisible();
        await expect(detalhes.locator('#evento-titulo')).toBeDisabled();
        await expect(detalhes.locator('#evento-data-fim')).toHaveValue('2026-12-02');
        await expect(detalhes.getByRole('button', { name: 'Salvar evento', exact: true })).toBeHidden();
        await expect(detalhes.getByRole('button', { name: 'Excluir', exact: true })).toBeHidden();

        await gestor.page.getByRole('button', { name: 'Editar evento Agenda E2E comum', exact: true }).first().click();
        const edicao = gestor.page.getByRole('dialog');
        await expect(edicao.locator('#evento-visibilidade')).toBeDisabled();
        await edicao.locator('#evento-titulo').fill('Agenda E2E comum revisada');
        await edicao.getByRole('button', { name: 'Salvar evento', exact: true }).click();
        await expect(gestor.page.getByRole('button', { name: 'Editar evento Agenda E2E comum revisada', exact: true })).toHaveCount(4);
        await gestor.page.getByRole('button', { name: 'Editar evento Agenda E2E comum revisada', exact: true }).first().click();
        await edicao.getByRole('button', { name: 'Excluir', exact: true }).click();
        await edicao.getByRole('button', { name: 'Confirmar exclusão', exact: true }).click();
        await expect(gestor.page.getByText('Evento excluído com sucesso!', { exact: true })).toBeVisible();
        await professor.page.reload();
        await expect(professor.page.getByRole('button', { name: /Ver evento Agenda E2E comum/ })).toHaveCount(0);
    } finally {
        await professor.context.close();
        await gestor.context.close();
    }
});

test('calendário navega entre meses e permite criar por teclado no celular', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await entrar(page, 'professor@example.com');
    const seletor = page.getByRole('button', { name: 'Ir para o mês', exact: true });
    await seletor.click();
    await expect(page.getByLabel('Ano', { exact: true })).toHaveValue('2026');
    await page.getByLabel('Ano', { exact: true }).selectOption('2028');
    await page.getByRole('link', { name: 'Fevereiro', exact: true }).click();
    await expect(page).toHaveURL(/\/agenda\?mes=2028-02$/);
    await expect(page.getByRole('heading', { name: 'Fevereiro de 2028' })).toBeVisible();
    await expect(page.getByRole('cell')).toHaveCount(35);
    await seletor.click();
    await expect(page.getByLabel('Ano', { exact: true })).toHaveValue('2028');
    await expect(page.getByRole('link', { name: 'Fevereiro', exact: true })).toHaveAttribute('aria-current', 'date');
    await page.keyboard.press('Escape');
    await expect(seletor).toBeFocused();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

    const dia = page.getByRole('button', { name: 'Adicionar evento em 29/02/2028', exact: true });
    await dia.focus();
    await dia.press('Enter');
    await expect(page.getByRole('dialog')).toBeVisible();
    await expect(page.locator('#evento-data-inicio')).toHaveValue('2028-02-29');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toBeHidden();
    await expect(dia).toBeFocused();
    await page.getByRole('link', { name: 'Próximo mês', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Março de 2028' })).toBeVisible();
    await page.getByRole('link', { name: 'Mês anterior', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Fevereiro de 2028' })).toBeVisible();
});
