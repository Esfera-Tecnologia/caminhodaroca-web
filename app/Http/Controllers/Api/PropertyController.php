<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\RelatedPartnerResource;
use App\Models\Property;
use App\Models\PropertyVisit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PropertyController extends Controller
{
    /**
     * Mapeia dias da semana português para inglês
     */
    private const DAY_MAPPING = [
        'segunda' => 'monday',
        'terça' => 'tuesday',
        'quarta' => 'wednesday',
        'quinta' => 'thursday',
        'sexta' => 'friday',
        'sábado' => 'saturday',
        'domingo' => 'sunday'
    ];

    /**
     * Estrutura padrão de horários
     */
    private const DEFAULT_OPENING_HOURS = [
        'monday'    => ['open' => null, 'close' => null, 'lunchBreak' => false],
        'tuesday'   => ['open' => null, 'close' => null, 'lunchBreak' => false],
        'wednesday' => ['open' => null, 'close' => null, 'lunchBreak' => false],
        'thursday'  => ['open' => null, 'close' => null, 'lunchBreak' => false],
        'friday'    => ['open' => null, 'close' => null, 'lunchBreak' => false],
        'saturday'  => ['open' => null, 'close' => null, 'lunchBreak' => false],
        'sunday'    => ['open' => null, 'close' => null, 'lunchBreak' => false],
        'custom'    => ''
    ];

    public function index(Request $request): JsonResponse
    {
        $user = $request->user() ?? Auth::guard('sanctum')->user();

        $query = Property::query()
            ->with(['categorias', 'subcategories', 'images', 'products', 'ratings'])
            ->active()
            ->approved();

        if ($keyword = $request->query('keyword')) {
            $query->where(function($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                  ->orWhere('descricao_servico', 'like', "%{$keyword}%");
            });
        }

        if ($categories = $request->query('categories')) {
            // Garantir que é array
            if (!is_array($categories)) {
                $categories = is_string($categories) ? explode(',', $categories) : [$categories];
            }
            // Filtrar e converter para inteiros
            $categories = array_filter(array_map('intval', $categories));

            if (!empty($categories)) {
                $query->whereHas('categorias', function($q) use ($categories) {
                    $q->whereIn('categories.id', $categories);
                });
            }
        }

        if ($subcategories = $request->query('subcategories')) {
            // Garantir que é array
            if (!is_array($subcategories)) {
                $subcategories = is_string($subcategories) ? explode(',', $subcategories) : [$subcategories];
            }
            // Filtrar e converter para inteiros
            $subcategories = array_filter(array_map('intval', $subcategories));

            if (!empty($subcategories)) {
                $query->whereHas('subcategories', function($q) use ($subcategories) {
                    $q->whereIn('subcategories.id', $subcategories);
                });
            }
        }

        // Filtro por localização(sujeito a mudanças pois tem que enviar nome da cidade e nao o ID)
        if ($propertyLocationId = $request->query('propertyLocationId')) {
            $query->where('cidade', 'like', "%{$propertyLocationId}%");
        }

        // Filtro por lista de favoritos (requer autenticação)
        if ($favoriteListId = $request->query('favorite_list_id')) {

            if (!$user) {
                return response()->json([
                    'message' => 'Usuário não autenticado'
                ], 401);
            }

            $query->whereHas('favoriteLists', function($q) use ($user, $favoriteListId) {
                $q->where('favorite_lists.id', $favoriteListId)
                  ->where('favorite_lists.user_id', $user->id);
            });
        }

        $properties = $query->get();

        if ($properties->isEmpty()) {
        return response()->json([], 200);
    }

        $properties = $properties->map(function($property) use ($user) {
            $favoriteLists = [];
            if ($user) {
                $favoriteLists = $property->favoriteLists()
                    ->where('user_id', $user->id)
                    ->pluck('favorite_lists.id')
                    ->toArray();
            }

            $isFavorited = !empty($favoriteLists);
            $isVisited = $user ? $property->visits()->where('user_id', $user->id)->exists() : false;

            return [
                'id' => $property->id,
                'name' => $property->name,
                'logo' => $property->logo,
                'type' => $property->type ?? 'Propriedade Rural',
                'rating' => round($property->average_rating, 1),
                'isFavorited' => $isFavorited,
                'isVisited' => $isVisited,
                'favorite_list_ids' => $favoriteLists,
                'location' => [
                    'city' => $property->city ?? 'Cidade não informada',
                    'coordinates' => [
                        'lat' => $property->latitude ?? 0,
                        'lng' => $property->longitude ?? 0,
                    ]
                ],
            ];
        });

        return response()->json($properties);
    }

    public function show(int $id, Request $request): JsonResponse
    {
        $property = Property::with(['categorias', 'subcategories', 'images', 'products', 'ratings'])
                           ->where('status', 'ativo')
                           ->find($id);

        if (!$property) {
            return response()->json([
                'message' => 'Propriedade não encontrada'
            ], 404);
        }

        // Verifica se o usuário está logado e se a propriedade está favoritada
        $user = $request->user() ?? Auth::guard('sanctum')->user();
        
        $favoriteLists = [];
        if ($user) {
            $favoriteLists = $property->favoriteLists()
                ->where('user_id', $user->id)
                ->pluck('favorite_lists.id')
                ->toArray();
        }

        $isFavorited = !empty($favoriteLists);
        $isVisited = $user ? $property->visits()->where('user_id', $user->id)->exists() : false;
        $userRating = $user ? ($property->ratings()->where('user_id', $user->id)->first()?->rating ?: null) : null;

        return response()->json([
            'id' => $property->id,
            'name' => $property->name,
            'logo' => $property->logo,
            'phone' => $property->phone,
            'rating' => round($property->average_rating, 1),
            'user_rating' => $userRating,
            'type' => $property->type ?? 'Propriedade Rural',
            'link_google_maps' => $property->google_maps_url ?? '',
            'isFavorited' => $isFavorited,
            'isVisited' => $isVisited,
            'favorite_list_ids' => $favoriteLists,
            'favorite_count' => count($favoriteLists),
            'address' => $this->formatAddress($property),
            'instagram' => $property->instagram ?? '',
            'location' => [
                'city' => $property->city ?? 'Cidade não informada',
                'state' => $property->state ?? 'Rio de Janeiro',
                'coordinates' => [
                    'lat' => $property->latitude ?? 0,
                    'lng' => $property->longitude ?? 0,
                ]
            ],
            'description' => $property->description ?? 'Descrição não disponível',
            'category' => $this->getCommaSeparatedNames($property->categorias, 'Categoria não informada'),
            'subcategory' => $this->getCommaSeparatedNames($property->subcategories, 'Subcategoria não informada'),
            'openingHours' => $this->formatOpeningHours($property),
            'products' => $this->getProductNames($property->products),
            'accessibility' => $property->accessibility ?? 'Informações de acessibilidade não disponíveis',
            'petPolicy' => $property->pet_policy ?? 'Política para animais não informada',
            'gallery' => $this->getGallery($property),
            'relatedPartners' => RelatedPartnerResource::collection($property->relatedPartners()),
        ]);
    }

    /**
     * Sincroniza a propriedade com as listas de favoritos do usuário
     */
    public function toggleFavorite(int $id, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Usuário não autenticado'
            ], 401);
        }

        $property = Property::where('status', 'ativo')->find($id);

        if (!$property) {
            return response()->json([
                'message' => 'Propriedade não encontrada'
            ], 404);
        }

        $request->validate([
            'list_ids' => 'present|array',
            'list_ids.*' => 'integer|exists:favorite_lists,id'
        ]);

        // Garantir que as listas pertencem ao usuário
        $userListIds = $user->favoriteLists()->pluck('id')->toArray();
        foreach ($request->list_ids as $listId) {
            if (!in_array($listId, $userListIds)) {
                return response()->json([
                    'message' => 'Uma ou mais listas informadas são inválidas.'
                ], 403);
            }
        }

        // Sincronizar
        $property->favoriteLists()->wherePivotIn('favorite_list_id', $userListIds)->detach();
        $property->favoriteLists()->attach($request->list_ids);

        return response()->json([
            'favorited' => !empty($request->list_ids),
            'favorite_list_ids' => $request->list_ids,
            'favorite_count' => count($request->list_ids),
            'message' => 'Favoritos atualizados com sucesso.'
        ]);
    }

    /**
     * Realiza o check-in do usuário na propriedade via QRCode
     */
    public function checkin(int $id, Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Usuário não autenticado'
            ], 401);
        }

        $property = Property::where('status', 'ativo')->find($id);

        if (!$property) {
            return response()->json([
                'message' => 'Propriedade não encontrada'
            ], 404);
        }

        $request->validate([
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
        ]);

        // 1. Verificar se já realizou check-in
        if ($property->visits()->where('user_id', $user->id)->exists()) {
            return response()->json([
                'message' => 'Check-in já realizado anteriormente nesta propriedade.'
            ], 422);
        }

        // 2. Validar distância (1000 metros)
        if (!$property->latitude || !$property->longitude) {
            return response()->json([
                'message' => 'Esta propriedade não possui coordenadas cadastradas para validar o check-in.'
            ], 422);
        }

        $distance = $this->haversineDistance(
            $request->latitude, 
            $request->longitude, 
            $property->latitude, 
            $property->longitude
        );

        if ($distance > 1000) {
            return response()->json([
                'message' => 'Você está muito longe da propriedade para realizar o check-in. Distância permitida: 1000m, sua distância atual: ' . round($distance) . 'm.',
                'distance' => round($distance)
            ], 403);
        }

        // 3. Registrar visita
        $property->visits()->create([
            'user_id' => $user->id,
            'checkin_latitude' => $request->latitude,
            'checkin_longitude' => $request->longitude,
        ]);

        return response()->json([
            'message' => 'Check-in realizado com sucesso! Visita registrada.',
            'isVisited' => true
        ]);
    }

    /**
     * Cálculo de distância entre dois pontos (Haversine Formula)
     * Retorna a distância em metros
     */
    private function haversineDistance($lat1, $lon1, $lat2, $lon2): float
    {
        $earthRadius = 6371000; // metros

        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) * sin($dLat / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($dLon / 2) * sin($dLon / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }

    /**
     * Formata o endereço da propriedade
     */
    private function formatAddress(Property $property): string
    {
        $enderecoPrincipal = $property->endereco_principal ?? '';

        if (empty($enderecoPrincipal)) {
            return 'Endereço não informado';
        }

        return $enderecoPrincipal;
    }

    /**
     * Obtém nomes separados por vírgula sem duplicatas
     */
    private function getCommaSeparatedNames($collection, string $default = 'Não informado'): string
    {
        return $collection->isNotEmpty()
            ? $collection->pluck('name')->unique()->implode(', ')
            : $default;
    }

    /**
     * Obtém nomes de produtos separados por vírgula
     */
    private function getProductNames($products): string
    {
        return $products->isNotEmpty()
            ? $products->pluck('nome')->unique()->implode(', ')
            : 'Produtos não informados';
    }

    /**
     * Obtém galeria de imagens da propriedade
     */
    private function getGallery(Property $property): array
    {
        $gallery = $property->images->pluck('image')->toArray();

        if (empty($gallery)) {
            return [
                'https://picsum.photos/200/300',
                'https://picsum.photos/200/300',
                'https://picsum.photos/200/300',
            ];
        }

        return $gallery;
    }

    /**
     * Formata horários de funcionamento conforme tipo de funcionamento
     */
    private function formatOpeningHours(Property $property): array
    {
        $openingHours = self::DEFAULT_OPENING_HOURS;
        $tipoFuncionamento = $property->tipo_funcionamento ?? 'todos';

        switch ($tipoFuncionamento) {
            case 'agendamento':
                return $this->formatAgendamentoHours($property, $openingHours);

            case 'personalizado':
                return $this->formatPersonalizadoHours($property, $openingHours);

            case 'fins':
                return $this->formatFinsHours($property, $openingHours);

            case 'todos':
            default:
                return $this->formatTodosHours($property, $openingHours);
        }
    }

    /**
     * Formata horários para tipo 'agendamento'
     */
    private function formatAgendamentoHours(Property $property, array $openingHours): array
    {
        $openingHours['custom'] = $property->observacoes_funcionamento ?? 'Abertura apenas sob agendamento com a equipe';
        return $openingHours;
    }

    /**
     * Formata horários para tipo 'personalizado'
     */
    private function formatPersonalizadoHours(Property $property, array $openingHours): array
    {
        $openingHours['custom'] = $property->observacoes_funcionamento ?? 'Horário personalizado - consulte a propriedade';
        return $openingHours;
    }

    /**
     * Formata horários para tipo 'fins' (apenas finais de semana)
     */
    private function formatFinsHours(Property $property, array $openingHours): array
    {
        $this->applyScheduleFromJson($property, $openingHours, ['saturday', 'sunday']);
        $openingHours['custom'] = 'Funcionamento apenas nos finais de semana';
        return $openingHours;
    }

    /**
     * Formata horários para tipo 'todos' (todos os dias)
     */
    private function formatTodosHours(Property $property, array $openingHours): array
    {
        $this->applyScheduleFromJson($property, $openingHours);
        $openingHours['custom'] = $property->observacoes_funcionamento ?? '';
        return $openingHours;
    }

    /**
     * Aplica horários do JSON da agenda personalizada
     */
    private function applyScheduleFromJson(Property $property, array &$openingHours, ?array $allowedDays = null): void
    {
        if (!$property->agenda_personalizada) {
            return;
        }

        $agenda = is_string($property->agenda_personalizada)
            ? json_decode($property->agenda_personalizada, true)
            : $property->agenda_personalizada;

        if (!is_array($agenda)) {
            return;
        }

        foreach ($agenda as $diaPt => $dados) {
            $diaEn = self::DAY_MAPPING[$diaPt] ?? null;

            if (!$diaEn || !isset($dados['ativo'])) {
                continue;
            }

            // Se allowedDays está definido, aplicar apenas para esses dias
            if ($allowedDays !== null && !in_array($diaEn, $allowedDays)) {
                continue;
            }

            if ($dados['ativo'] == '1' || $dados['ativo'] === true) {
                $openingHours[$diaEn] = [
                    'open' => $dados['abertura'] ?? null,
                    'close' => $dados['fechamento'] ?? null,
                    'lunchBreak' => ($dados['fecha_almoco'] == '1' || $dados['fecha_almoco'] === true)
                ];
            }
        }
    }


    public function autocomplete(Request $request)
    {
        $keyword = $request->query('keyword');

        if(! $keyword || strlen($keyword) < 3) {
            return response()->json([]);
        }
        $results = Property::query()
            ->where(function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                ->orWhere('descricao_servico', 'like', "%{$keyword}%");
            })
            ->active()
            ->approved()
            ->get(['id', 'name'])
            ->map(function ($item) {
                return [
                    'label' => $item->name,
                    'value' => $item->id,
                ];
            });
        return response()->json($results);
    }
}
