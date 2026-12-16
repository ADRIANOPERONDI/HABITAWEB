<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Services\PropertyService;

class PropertyController extends BaseController
{
    protected PropertyService $propertyService;
    protected \App\Services\ClientService $clientService;

    public function __construct()
    {
        $this->propertyService = new PropertyService();
        $this->clientService = new \App\Services\ClientService();
    }

    /**
     * Converte um endereço em lat/lng para o formulário de imóvel.
     *
     * Existe para que o navegador PARE de ter a sua própria escada de
     * consultas. Havia duas implementações da mesma lógica e a do navegador
     * era a antiga: sem UF em nenhum degrau (o bug que mandou 52 imóveis para
     * Goiás), sem o filtro de classe no degrau de bairro (o que levou 36 para
     * um órgão público na rodovia), sem consulta estruturada e sem cache.
     * Consertar o servidor não consertava o cadastro manual.
     *
     * Agora os dois caminhos passam por NominatimGeocoder. De quebra o
     * formulário herda o cache de 30 dias — o antigo disparava no blur de
     * quatro campos contra um serviço que permite 1 requisição por segundo.
     */
    public function geocode()
    {
        $endereco = [
            'rua'    => trim((string) $this->request->getPost('rua')),
            'numero' => trim((string) $this->request->getPost('numero')),
            'bairro' => trim((string) $this->request->getPost('bairro')),
            'cidade' => trim((string) $this->request->getPost('cidade')),
            'estado' => trim((string) $this->request->getPost('estado')),
        ];

        if ($endereco['cidade'] === '') {
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Informe ao menos a cidade para localizar no mapa.',
            ]);
        }

        $coordenadas = service('geocoder')->geocode($endereco);

        if ($coordenadas === null) {
            // Não é erro: endereço rural ou de loteamento novo simplesmente
            // não existe no OpenStreetMap. O formulário avisa e o usuário
            // posiciona o pino à mão — que é o caminho previsto, não a exceção.
            return $this->response->setJSON([
                'success' => false,
                'message' => 'Não foi possível localizar este endereço. Arraste o pino no mapa para marcar a posição.',
            ]);
        }

        $precisao = $coordenadas['precisao'] ?? null;

        return $this->response->setJSON([
            'success'   => true,
            'latitude'  => $coordenadas['lat'],
            'longitude' => $coordenadas['lng'],
            // O formulário troca o "posição encontrada" por este aviso quando
            // o ponto é só a rua, o bairro ou a cidade — sem ele o corretor
            // salvava achando que o pino estava em cima do imóvel.
            'precisao'  => $precisao,
            'aviso'     => \App\Libraries\Geo\GeoPrecisao::aviso($precisao),
        ]);
    }

    /**
     * Lista imóveis com filtros
     */
    public function index()
    {
        $filters = [
            'status' => $this->request->getGet('status'),
            'account_type' => $this->request->getGet('account_type'),
            'term'   => $this->request->getGet('term'),
            'geo'    => $this->request->getGet('geo'),
            'show_deleted' => $this->request->getGet('view') === 'deleted'
        ];

        $user = auth()->user();
        $isAdmin = $user->inGroup('superadmin', 'admin');
        
        $accounts = [];
        if ($isAdmin) {
            $filters['account_id'] = $this->request->getGet('account_id');
            // Carrega contas via service
            $accountService = new \App\Services\AccountService();
            $accounts = $accountService->getAllAccountsSortedByName();
        } elseif ($user->account_id) {
            $filters['account_id'] = $user->account_id;
            
            if ($user->inGroup('imobiliaria_corretor') && !$user->inGroup('imobiliaria_admin')) {
                $filters['user_id_responsavel'] = $user->id;
            }
        } else {
            $filters['account_id'] = -1;
        }

        if (empty($filters['status'])) {
            $filters['status'] = 'ALL';
        }

        $data = $this->propertyService->listProperties($filters);
        
        $destaqueStats = null;
        if ($user->account_id) {
            $destaqueStats = $this->propertyService->canMarkAsDestaque($user->account_id);
        }

        return view('Admin/Properties/index', [
            'properties' => $data['properties'],
            'pager'      => $data['pager'],
            'filters'    => $filters,
            'accounts'   => $accounts,
            'currentView' => $this->request->getGet('view') ?? 'active',
            'destaqueStats' => $destaqueStats
        ]);
    }

    public function new()
    {
        $user = auth()->user();
        $isAdmin = $user->inGroup('superadmin', 'admin');
        $accounts = [];
        if ($isAdmin) {
             $accountService = new \App\Services\AccountService();
             $accounts = $accountService->getAllAccountsSortedByName();
        }

        $brokers = $user->account_id ? $this->propertyService->getBrokers($user->account_id) : [];

        return view('Admin/Properties/form', [
            'property' => null,
            'clients'  => [],
            'brokers'  => $brokers,
            'accounts' => $accounts,
            'isAdmin'  => $isAdmin
        ]);
    }

    public function create()
    {
        $data = $this->request->getPost();
        
        $user = auth()->user();
        $isAdmin = $user->inGroup('superadmin', 'admin');
        
        if ($user && $user->account_id && (!$isAdmin || empty($data['account_id']))) {
            $data['account_id'] = $user->account_id;
        }

        if (!empty($data['is_destaque'])) {
            $isAdmin = $user->inGroup('superadmin', 'admin');
            $check = $this->propertyService->canMarkAsDestaque($data['account_id'], null, $isAdmin);
            if (!$check['allowed']) {
                if ($this->request->isAJAX()) {
                    return $this->response->setJSON(['success' => false, 'message' => $check['message']]);
                }
                return redirect()->back()->withInput()->with('error', $check['message']);
            }
        }

        $isAdmin = $user->inGroup('superadmin', 'admin');
        $result = $this->propertyService->trySaveProperty($data, null, $isAdmin);

        if ($this->request->isAJAX()) {
            if ($result['success']) {
                $id = $result['data']->id ?? null;
                return $this->response->setJSON([
                    'success' => true, 
                    'message' => $result['message'],
                    'id'      => $id,
                    'redirect' => ($data['status'] ?? '') === 'ACTIVE' ? site_url('admin/properties') : null
                ]);
            }
            return $this->response->setJSON(['success' => false, 'errors' => $result['errors'], 'message' => 'Erro ao salvar imóvel']);
        }

        if ($result['success']) {
            return redirect()->to('admin/properties')->with('message', $result['message']);
        }

        return redirect()->back()->withInput()->with('errors', $result['errors']);
    }

    public function edit($id)
    {
        $user = auth()->user();
        $details = $this->propertyService->getPropertyDetails($id);

        if (!$details || !isset($details['property'])) {
            return redirect()->back()->with('error', 'Imóvel não encontrado');
        }

        $property = $details['property'];

        $isAdmin = $user->inGroup('superadmin', 'admin');
        
        if (!$isAdmin) {
            if (!$user->account_id || $property->account_id != $user->account_id) {
                 return redirect()->back()->with('error', 'Acesso negado a este imóvel');
            }
        }

        if ($user->inGroup('imobiliaria_corretor') && !$user->inGroup('imobiliaria_admin')) {
            if ($property->user_id_responsavel != $user->id) {
                 return redirect()->back()->with('error', 'Você só pode editar seus próprios imóveis');
            }
        }

        $brokers = $user->account_id ? $this->propertyService->getBrokers($user->account_id) : [];

        $clients = [];
        if (!empty($property->client_id)) {
            $client = $this->clientService->getClient($property->client_id, $property->account_id);
            if ($client) {
                $clients[] = $client;
            }
        }

        $accounts = [];
        if ($isAdmin) {
             $accountService = new \App\Services\AccountService();
             $accounts = $accountService->getAllAccountsSortedByName();
        }

        return view('Admin/Properties/form', [
            'property' => $property,
            'clients'  => $clients,
            'brokers'  => $brokers,
            'accounts' => $accounts,
            'isAdmin'  => $isAdmin
        ]);
    }

    public function update($id)
    {
        log_message('emergency', '[PropertyController] Update entry for ID: ' . $id);
        
        // Uso do service para buscar os detalhes e verificação de segurança inclusa
        $details = $this->propertyService->getPropertyDetails($id);
        $property = $details['property'] ?? null;

        if (!$property) {
            return redirect()->back()->with('error', 'Imóvel não encontrado');
        }

        $user = auth()->user();
        $isAdmin = $user->inGroup('superadmin', 'admin');

        if (!$isAdmin) {
            if (!$user->account_id || $property->account_id != $user->account_id) {
                 return redirect()->back()->with('error', 'Acesso negado a este imóvel');
            }
        }

        $data = $this->request->getPost();
        if (!$isAdmin) {
            unset($data['account_id']);
        }

        // Imóvel espelhado de uma plataforma externa é read-only nos campos que
        // o sync sobrescreve — a guarda em si vive dentro de
        // PropertyService::trySaveProperty() (única, vale pra todo chamador:
        // este controller, a API v1 e o próprio sync). O `disabled` do
        // formulário é conveniência visual, não barreira.
        $result = $this->propertyService->trySaveProperty($data, $id, $isAdmin);

        if (! empty($result['ignored_fields']) && $result['success']) {
            $result['message'] = 'Alterações salvas. Os campos sincronizados com a integração foram ignorados — '
                . 'altere-os no sistema de origem.';
        }
        log_message('emergency', '[PropertyController] Result from Service: ' . json_encode($result));

        if ($this->request->isAJAX()) {
            if ($result['success']) {
                return $this->response->setJSON([
                    'success' => true, 
                    'message' => $result['message'],
                    'redirect' => ($data['status'] ?? '') === 'ACTIVE' ? site_url('admin/properties') : null
                ]);
            }
            return $this->response->setJSON(['success' => false, 'errors' => $result['errors'], 'message' => 'Erro ao atualizar imóvel']);
        }

        if ($result['success']) {
             return redirect()->to('admin/properties')->with('message', $result['message']);
        }

        return redirect()->back()->withInput()->with('errors', $result['errors']);
    }

    public function delete($id)
    {
        $user = auth()->user();
        // Chamada ao service para buscar com deletados
        $property = $this->propertyService->getPropertyWithDeleted($id);

        if (!$property) {
            return $this->response->setJSON(['success' => false, 'message' => 'Imóvel não encontrado.']);
        }

        $isAdmin = $user->inGroup('superadmin', 'admin');
        if (!$isAdmin) {
            if (!$user->account_id || $property->account_id != $user->account_id) {
                return $this->response->setJSON(['success' => false, 'message' => 'Acesso negado.']);
            }
        }

        // Imóvel espelhado de integração pausa em vez de apagar: o vínculo com
        // a origem sobrevive, e sem isso o próximo sync não teria como saber
        // que o tenant tentou removê-lo — ele simplesmente reapareceria.
        $resultado = $this->propertyService->deleteOrPauseProperty((int) $id);

        if ($resultado['success']) {
            $mensagem = $resultado['paused']
                ? 'Imóvel pausado — ele é espelhado de uma integração, então não pode ser removido por aqui. '
                    . 'Ficará fora do site enquanto estiver pausado.'
                : 'Imóvel desativado com sucesso.';

            return $this->response->setJSON(['success' => true, 'message' => $mensagem]);
        }

        return $this->response->setJSON(['success' => false, 'message' => 'Erro ao desativar imóvel.']);
    }

    /**
     * POST admin/properties/bulk-status — publica (ou pausa) vários imóveis.
     *
     * Existe porque uma importação de integração entra inteira como rascunho
     * (ver IntegrationService::MANAGED_FIELDS e o initial_status do conector):
     * sem isto, publicar 96 imóveis importados é abrir 96 formulários.
     *
     * Aceita `ids[]` (o que estiver marcado na lista) ou
     * `scope=imported_drafts` (todos os rascunhos vindos de integração).
     * Cada item passa por trySaveProperty(), então o limite do plano vale
     * item a item — publicar em lote não é um atalho pra furá-lo.
     */
    public function bulkStatus()
    {
        $user      = auth()->user();
        $isAdmin   = $user->inGroup('superadmin', 'admin');
        $accountId = (int) ($user->account_id ?? 0);
        $status    = strtoupper((string) $this->request->getPost('status'));

        if (! in_array($status, ['ACTIVE', 'PAUSED'], true)) {
            return $this->response->setJSON(['success' => false, 'message' => 'Status inválido.']);
        }

        if ($this->request->getPost('scope') === 'imported_drafts') {
            $ids = model(\App\Models\PropertyExternalRefModel::class)
                ->draftPropertyIdsFor($accountId, (string) $this->request->getPost('provider_code') ?: 'simob');
        } else {
            $ids = array_map('intval', (array) $this->request->getPost('ids'));
        }

        $ids = array_values(array_filter(array_unique($ids)));

        if ($ids === []) {
            return $this->response->setJSON(['success' => false, 'message' => 'Nenhum imóvel selecionado.']);
        }

        $alterados = 0;
        $recusados = [];

        foreach ($ids as $id) {
            $property = model(\App\Models\PropertyModel::class)->find($id);

            // Escopo por conta é responsabilidade de quem consulta (ver
            // CLAUDE.md): sem isto, um POST com ids de outra conta publicaria
            // imóvel alheio.
            if (! $property || (! $isAdmin && (int) $property->account_id !== $accountId)) {
                continue;
            }

            if ($property->status === $status) {
                continue;
            }

            $resultado = $this->propertyService->trySaveProperty(['status' => $status], $id, $isAdmin, true);

            if ($resultado['success']) {
                $alterados++;
                continue;
            }

            $recusados[] = $property->titulo . ': ' . ($resultado['message'] ?? 'não foi possível salvar');
        }

        $verbo = $status === 'ACTIVE' ? 'publicado(s)' : 'pausado(s)';

        return $this->response->setJSON([
            'success'   => true,
            'changed'   => $alterados,
            'refused'   => count($recusados),
            'message'   => $recusados === []
                ? "{$alterados} imóvel(is) {$verbo}."
                : "{$alterados} imóvel(is) {$verbo}. " . count($recusados) . ' não puderam ser alterados (limite do plano?).',
            'details'   => array_slice($recusados, 0, 5),
        ]);
    }

    public function restore($id)
    {
        $user = auth()->user();
        // Chamada ao service para buscar apenas deletados
        $property = $this->propertyService->getPropertyOnlyDeleted($id);

        if (!$property) {
            return $this->response->setJSON(['success' => false, 'message' => 'Imóvel não encontrado ou já está ativo.']);
        }

        $isAdmin = $user->inGroup('superadmin', 'admin');
        if (!$isAdmin) {
             if (!$user->account_id || $property->account_id != $user->account_id) {
                return $this->response->setJSON(['success' => false, 'message' => 'Acesso negado.']);
            }
        }

        if ($this->propertyService->restoreProperty($id)) {
            return $this->response->setJSON(['success' => true, 'message' => 'Imóvel restaurado com sucesso!']);
        }

        return $this->response->setJSON(['success' => false, 'message' => 'Erro ao restaurar imóvel.']);
    }

    public function markAsClosed($id)
    {
        $user = auth()->user();
        // Service para buscar detalhes
        $details = $this->propertyService->getPropertyDetails($id);
        $property = $details['property'] ?? null;

        if (!$property) {
             return $this->response->setJSON(['success' => false, 'message' => 'Imóvel não encontrado.']);
        }

        $isAdmin = $user->inGroup('superadmin', 'admin');
        if (!$isAdmin) {
            if (!$user->account_id || $property->account_id != $user->account_id) {
                return $this->response->setJSON(['success' => false, 'message' => 'Acesso negado.']);
            }
        }

        $reason = $this->request->getPost('reason');
        $leadId = $this->request->getPost('lead_id');
        $value  = $this->request->getPost('closing_value');
        $notes  = $this->request->getPost('closing_notes');

        if (empty($reason)) {
             return $this->response->setJSON(['success' => false, 'message' => 'O motivo do fechamento é obrigatório.']);
        }

        $additionalData = [
            'closing_value' => $value,
            'closing_notes' => $notes
        ];

        if ($this->propertyService->markAsClosed($id, $reason, $leadId, $additionalData)) {
            return $this->response->setJSON(['success' => true, 'message' => 'Anúncio encerrado com sucesso!']);
        }

        return $this->response->setJSON(['success' => false, 'message' => 'Erro ao encerrar anúncio.']);
    }

    public function getLeadsForClosure($id)
    {
        $user = auth()->user();
        // Check ownership before listing leads
        $details = $this->propertyService->getPropertyDetails($id);
        $property = $details['property'] ?? null;

        if (!$property) {
            return $this->response->setJSON([]);
        }

        $isAdmin = $user->inGroup('superadmin', 'admin');
        if (!$isAdmin) {
            if (!$user->account_id || $property->account_id != $user->account_id) {
                return $this->response->setJSON([]); // Or error
            }
        }
        
        // Chamada ao service para buscar leads
        $leads = $this->propertyService->getLeadsForClosure((int)$id);

        return $this->response->setJSON($leads);
    }

    public function checkDestaqueLimit()
    {
        $id = $this->request->getGet('id');
        $user = auth()->user();
        
        if (!$user->account_id) {
            return $this->response->setJSON(['allowed' => false, 'message' => 'Conta não encontrada.']);
        }

        $isAdmin = $user->inGroup('superadmin', 'admin');
        $check = $this->propertyService->canMarkAsDestaque($user->account_id, $id ? (int)$id : null, $isAdmin);
        return $this->response->setJSON($check);
    }

    public function toggleDestaque($id)
    {
        $user = auth()->user();
        $details = $this->propertyService->getPropertyDetails($id);
        $property = $details['property'] ?? null;

        if (!$property) return $this->response->setJSON(['success' => false, 'message' => 'Imóvel não encontrado.']);

        $isAdmin = $user->inGroup('superadmin', 'admin');
        if (!$isAdmin) {
             if (!$user->account_id || $property->account_id != $user->account_id) {
                 return $this->response->setJSON(['success' => false, 'message' => 'Acesso negado.']);
             }
        }

        // Toggle state
        $newState = !$property->is_destaque;
        
        // Call Service
        $result = $this->propertyService->setPlanHighlight($id, $newState);
        
        return $this->response->setJSON($result);
    }

    /**
     * Retorna corretores de uma conta específica (AJAX para Admin)
     */
    public function getBrokersByAccount()
    {
        $user = auth()->user();
        if (!$user->inGroup('superadmin', 'admin')) {
            return $this->response->setJSON([]);
        }

        $accountId = $this->request->getGet('account_id');
        if (!$accountId) return $this->response->setJSON([]);

        $brokers = $this->propertyService->getBrokers((int)$accountId);
        
        // Formata para facilitar no JS
        $data = array_map(function($b) {
            return [
                'id'   => $b->id,
                'nome' => $b->getDisplayName()
            ];
        }, $brokers);

        return $this->response->setJSON($data);
    }
}
