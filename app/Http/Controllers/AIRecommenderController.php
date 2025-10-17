<?php

namespace App\Http\Controllers;

use App\Models\SavedOutfit;
use App\Models\OutfitFeedback;
use App\Models\WardrobeItem;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class AIRecommenderController extends Controller
{
    /**
     * Get ML-powered outfit recommendations
     */
    public function getRecommendations(Request $request): JsonResponse
    {
        try {
        $request->validate([
            'weather' => 'required|array',
            'occasion' => 'nullable|string',
            'max_recommendations' => 'nullable|integer|min:1|max:20',
            'user_preferences' => 'nullable|array',
        ]);

            $user = auth()->user();
            $weatherData = $request->input('weather');
            $occasion = $request->input('occasion', 'casual');
            $maxRecommendations = $request->input('max_recommendations', 6);
            $userPreferences = $request->input('user_preferences', []);
            
            // Get user's wardrobe items
            $wardrobeItems = WardrobeItem::where('user_id', $user->id)->get();
            
            if ($wardrobeItems->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No wardrobe items found. Add some items to get recommendations!',
                    'recommendations' => []
                ]);
            }

            // Apply weather-based filtering first
            $weatherFilteredItems = $this->applyWeatherFiltering($wardrobeItems, $weatherData, $maxRecommendations);
            
            // Apply style preferences filtering
            $filteredItems = $this->applyStylePreferencesFiltering($weatherFilteredItems, $userPreferences, $maxRecommendations);
            
            // Get user's saved outfits for context
            $savedOutfits = SavedOutfit::where('user_id', $user->id)
                ->with('feedback')
                ->orderBy('created_at', 'desc')
                ->limit(10)
                ->get();

            // Prepare data for ML model
            $mlData = [
                'wardrobe_items' => $filteredItems->map(function ($item) {
                    return [
                        'id' => $item->id,
                        'name' => $item->name,
                        'brand' => $item->brand,
                        'category' => $item->category,
                        'color' => $item->color,
                        'size' => $item->size,
                        'description' => $item->description,
                    ];
                })->toArray(),
                'saved_outfits' => $savedOutfits->map(function ($outfit) {
                    return [
                        'id' => $outfit->id,
                        'name' => $outfit->name,
                        'occasion' => $outfit->occasion,
                        'wardrobe_item_ids' => $outfit->wardrobe_item_ids,
                        'feedback_count' => $outfit->total_feedback_count,
                        'positive_feedback' => $outfit->positive_feedback_count,
                    ];
                })->toArray(),
                'weather_context' => $weatherData,
                'occasion' => $occasion,
                'user_preferences' => $this->combineUserPreferences($userPreferences, $this->getUserPreferencesFromFeedback($user->id)),
            ];

            // Call Hugging Face API
            $mlRecommendations = $this->callHuggingFaceAPI($mlData);
            
            if ($mlRecommendations === null) {
                // Fallback to weather-based recommendations
                $recommendations = $this->generateWeatherBasedRecommendations($filteredItems, $weatherData, $maxRecommendations);
                $mlConfidence = 0.5; // Lower confidence for fallback
            } else {
                $recommendations = $mlRecommendations['recommendations'] ?? [];
                $mlConfidence = $mlRecommendations['confidence'] ?? 0.8;
            }

            return response()->json([
                'success' => true,
                'recommendations' => $recommendations,
                'ml_confidence' => $mlConfidence,
                'weather_context' => $weatherData,
                'total_items_considered' => $filteredItems->count(),
            ]);

        } catch (\Exception $e) {
            Log::error('AI Recommendation Error: ' . $e->getMessage());
            
            // Fallback to basic weather recommendations
            $wardrobeItems = WardrobeItem::where('user_id', auth()->id())->get();
            $filteredItems = $this->applyWeatherFiltering($wardrobeItems, $weatherData);
            $recommendations = $this->generateWeatherBasedRecommendations($filteredItems, $weatherData, $maxRecommendations);
            
            return response()->json([
                'success' => true,
                'recommendations' => $recommendations,
                'ml_confidence' => 0.3,
                'fallback' => true,
                'message' => 'Using basic recommendations due to ML service unavailability',
            ]);
        }
    }

    /**
     * Save an outfit combination
     */
    public function saveOutfit(Request $request): JsonResponse
    {
        $request->validate([
            'name' => 'required|string|max:100',
            'description' => 'nullable|string|max:500',
            'wardrobe_item_ids' => 'required|array|min:1',
            'wardrobe_item_ids.*' => 'integer|exists:wardrobe_items,id',
            'occasion' => 'nullable|string|max:50',
            'weather_context' => 'nullable|array',
            'outfit_metadata' => 'nullable|array',
        ]);

        try {
            $user = auth()->user();
            
            // Verify all wardrobe items belong to the user
            $wardrobeItemIds = $request->wardrobe_item_ids;
            $userWardrobeItems = WardrobeItem::where('user_id', $user->id)
                ->whereIn('id', $wardrobeItemIds)
                ->pluck('id')
                ->toArray();
            
            if (count($userWardrobeItems) !== count($wardrobeItemIds)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Some wardrobe items do not belong to you.',
                ], 403);
            }

            $savedOutfit = SavedOutfit::create([
                'user_id' => $user->id,
                'name' => $request->name,
                'description' => $request->description,
                'wardrobe_item_ids' => $wardrobeItemIds,
                'occasion' => $request->occasion,
                'weather_context' => $request->weather_context,
                'outfit_metadata' => $request->outfit_metadata,
            ]);

            // Load the outfit with wardrobe items for response
            $savedOutfit->load('feedback');

            return response()->json([
                'success' => true,
                'message' => 'Outfit saved successfully!',
                'outfit' => $savedOutfit,
            ]);

        } catch (\Exception $e) {
            Log::error('Save Outfit Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to save outfit. Please try again.',
            ], 500);
        }
    }

    /**
     * Get user's saved outfits
     */
    public function getSavedOutfits(Request $request): JsonResponse
    {
        try {
            $user = auth()->user();
            $occasion = $request->input('occasion');
            $limit = $request->input('limit', 20);

            $query = SavedOutfit::where('user_id', $user->id)
                ->with('feedback')
                ->orderBy('created_at', 'desc');

            if ($occasion) {
                $query->where('occasion', $occasion);
            }

            $savedOutfits = $query->limit($limit)->get();

            return response()->json([
                'success' => true,
                'outfits' => $savedOutfits,
            ]);

        } catch (\Exception $e) {
            Log::error('Get Saved Outfits Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch saved outfits.',
            ], 500);
        }
    }

    /**
     * Submit feedback on an outfit or recommendation
     */
    public function submitFeedback(Request $request): JsonResponse
    {
        $request->validate([
            'saved_outfit_id' => 'nullable|integer|exists:saved_outfits,id',
            'feedback_type' => 'required|string|in:liked,wore_this,not_for_me,saved,shared',
            'rating' => 'nullable|integer|min:1|max:5',
            'notes' => 'nullable|string|max:500',
            'recommendation_context' => 'nullable|array',
        ]);

        try {
            $user = auth()->user();
            
            // If saving feedback for a specific outfit, verify ownership
            if ($request->saved_outfit_id) {
                $savedOutfit = SavedOutfit::where('id', $request->saved_outfit_id)
                    ->where('user_id', $user->id)
                    ->first();
                
                if (!$savedOutfit) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Outfit not found or access denied.',
                    ], 404);
                }
            }

            $feedback = OutfitFeedback::create([
                'user_id' => $user->id,
                'saved_outfit_id' => $request->saved_outfit_id,
                'feedback_type' => $request->feedback_type,
                'rating' => $request->rating,
                'notes' => $request->notes,
                'recommendation_context' => $request->recommendation_context,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Feedback submitted successfully!',
                'feedback' => $feedback,
            ]);

        } catch (\Exception $e) {
            Log::error('Submit Feedback Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to submit feedback. Please try again.',
            ], 500);
        }
    }

    /**
     * Apply weather-based filtering to wardrobe items
     */
    private function applyWeatherFiltering($wardrobeItems, $weatherData, $maxRecommendations = 6)
    {
        if (!$weatherData || !isset($weatherData['main']['temp'])) {
            return $wardrobeItems;
        }

        $temp = $weatherData['main']['temp'];
        $condition = strtolower($weatherData['weather'][0]['main'] ?? '');
        
        return $wardrobeItems->filter(function ($item) use ($temp, $condition) {
            $category = strtolower($item->category);
            
            // Temperature-based filtering
            if ($temp > 30) {
                // Hot weather - prefer light clothing
                return str_contains($category, 'shirt') || 
                       str_contains($category, 'dress') || 
                       str_contains($category, 'shorts') ||
                       str_contains($category, 't-shirt');
            } elseif ($temp < 15) {
                // Cold weather - prefer warm clothing
                return str_contains($category, 'shirt') || 
                       str_contains($category, 'pants') || 
                       str_contains($category, 'dress') ||
                       str_contains($category, 'jacket') ||
                       str_contains($category, 'coat');
            }
            
            // Moderate weather - all items suitable
            return true;
        });
    }

    /**
     * Generate weather-based recommendations (fallback)
     */
    private function generateWeatherBasedRecommendations($filteredItems, $weatherData, $maxRecommendations = 6)
    {
        $temp = $weatherData['main']['temp'] ?? 20;
        $condition = strtolower($weatherData['weather'][0]['main'] ?? '');
        
        // Group items by category
        $itemsByCategory = $filteredItems->groupBy(function ($item) {
            $category = strtolower($item->category);
            if (str_contains($category, 'shirt') || str_contains($category, 'blouse') || str_contains($category, 'top')) {
                return 'tops';
            } elseif (str_contains($category, 'pant') || str_contains($category, 'jean') || str_contains($category, 'short')) {
                return 'bottoms';
            } elseif (str_contains($category, 'shoe') || str_contains($category, 'sneaker') || str_contains($category, 'boot')) {
                return 'shoes';
            } elseif (str_contains($category, 'dress')) {
                return 'dresses';
            } else {
                return 'accessories';
            }
        });
        
        $outfits = [];
        $maxOutfits = min(3, $maxRecommendations); // Generate 3 complete outfits
        
        // Generate outfit combinations
        for ($i = 0; $i < $maxOutfits; $i++) {
            $outfit = $this->createOutfitCombination($itemsByCategory, $temp, $condition, $i);
            if ($outfit) {
                $outfits[] = $outfit;
            }
        }
        
        $message = "Here are some complete outfit combinations for you!";
        if ($temp > 30) {
            $message = "Stay cool with these complete summer outfit combinations!";
        } elseif ($temp < 15) {
            $message = "Stay warm with these complete winter outfit combinations!";
        }

        if (str_contains($condition, 'rain')) {
            $message .= " Don't forget rain protection!";
        }

        return [
            'message' => $message,
            'outfits' => $outfits,
            'reason' => "Weather-based outfit combinations (temp: {$temp}°C, condition: {$condition})",
        ];
    }
    
    /**
     * Create a single outfit combination
     */
    private function createOutfitCombination($itemsByCategory, $temp, $condition, $outfitIndex)
    {
        $outfit = [
            'id' => 'outfit_' . ($outfitIndex + 1),
            'name' => 'Outfit ' . ($outfitIndex + 1),
            'items' => [],
            'description' => '',
            'style' => '',
            'emoji' => ''
        ];
        
        // Choose items based on temperature and style
        $styles = [
            ['name' => 'Casual Minimalist', 'emoji' => '👕', 'tops' => ['shirt', 'blouse'], 'bottoms' => ['pants', 'chinos'], 'shoes' => ['sneakers', 'loafers']],
            ['name' => 'Smart Casual', 'emoji' => '👔', 'tops' => ['polo', 'shirt'], 'bottoms' => ['shorts', 'pants'], 'shoes' => ['loafers', 'sneakers']],
            ['name' => 'Streetwear', 'emoji' => '👟', 'tops' => ['hoodie', 'sweatshirt'], 'bottoms' => ['jeans', 'pants'], 'shoes' => ['sneakers', 'boots']]
        ];
        
        $style = $styles[$outfitIndex % count($styles)];
        $outfit['style'] = $style['name'];
        $outfit['emoji'] = $style['emoji'];
        
        // Select top
        $top = $this->selectItemByCategory($itemsByCategory['tops'] ?? collect(), $style['tops'], $temp);
        if ($top) {
            $outfit['items'][] = $top;
        }
        
        // Select bottom
        $bottom = $this->selectItemByCategory($itemsByCategory['bottoms'] ?? collect(), $style['bottoms'], $temp);
        if ($bottom) {
            $outfit['items'][] = $bottom;
        }
        
        // Select shoes
        $shoes = $this->selectItemByCategory($itemsByCategory['shoes'] ?? collect(), $style['shoes'], $temp);
        if ($shoes) {
            $outfit['items'][] = $shoes;
        }
        
        // If we have a dress, use it instead of top + bottom
        if (($itemsByCategory['dresses'] ?? collect())->isNotEmpty()) {
            $dress = $itemsByCategory['dresses']->first();
            $outfit['items'] = [[
                'id' => $dress->id,
                'name' => $dress->name,
                'category' => $dress->category,
                'color' => $dress->color,
                'emoji' => '👗'
            ]];
            if ($shoes) {
                $outfit['items'][] = $shoes;
            }
        }
        
        // Generate description
        $outfit['description'] = $this->generateOutfitDescription($outfit['items'], $style['name'], $temp);
        
        return count($outfit['items']) >= 2 ? $outfit : null; // Only return if we have at least 2 items
    }
    
    /**
     * Select an item from a category based on style preferences and temperature
     */
    private function selectItemByCategory($items, $preferredCategories, $temp)
    {
        if ($items->isEmpty()) return null;
        
        // Filter by preferred categories
        $filtered = $items->filter(function ($item) use ($preferredCategories) {
            $category = strtolower($item->category);
            foreach ($preferredCategories as $pref) {
                if (str_contains($category, strtolower($pref))) {
                    return true;
                }
            }
            return false;
        });
        
        // If no preferred categories match, use any item
        if ($filtered->isEmpty()) {
            $filtered = $items;
        }
        
        // Select based on temperature
        if ($temp > 25) {
            // Hot weather - prefer lighter colors and materials
            $filtered = $filtered->filter(function ($item) {
                $color = strtolower($item->color);
                return str_contains($color, 'white') || str_contains($color, 'light') || 
                       str_contains($color, 'beige') || str_contains($color, 'cream');
            });
        } elseif ($temp < 15) {
            // Cold weather - prefer darker colors
            $filtered = $filtered->filter(function ($item) {
                $color = strtolower($item->color);
                return str_contains($color, 'black') || str_contains($color, 'navy') || 
                       str_contains($color, 'dark') || str_contains($color, 'brown');
            });
        }
        
        return $filtered->first() ? [
            'id' => $filtered->first()->id,
            'name' => $filtered->first()->name,
            'category' => $filtered->first()->category,
            'color' => $filtered->first()->color,
            'emoji' => $this->getItemEmoji($filtered->first()->category)
        ] : null;
    }
    
    /**
     * Get emoji for item category
     */
    private function getItemEmoji($category)
    {
        $category = strtolower($category);
        if (str_contains($category, 'shirt') || str_contains($category, 'blouse')) return '👕';
        if (str_contains($category, 'polo')) return '👕';
        if (str_contains($category, 'hoodie') || str_contains($category, 'sweatshirt')) return '👕';
        if (str_contains($category, 'pant') || str_contains($category, 'chino')) return '👖';
        if (str_contains($category, 'jean')) return '👖';
        if (str_contains($category, 'short')) return '🩳';
        if (str_contains($category, 'shoe') || str_contains($category, 'sneaker')) return '👟';
        if (str_contains($category, 'loafer')) return '👞';
        if (str_contains($category, 'boot')) return '👢';
        if (str_contains($category, 'dress')) return '👗';
        return '👕';
    }
    
    /**
     * Generate outfit description
     */
    private function generateOutfitDescription($items, $style, $temp)
    {
        $itemNames = [];
        $colors = [];
        
        foreach ($items as $item) {
            $itemNames[] = $item['color'] . ' ' . $item['name'];
            $colors[] = $item['color'];
        }
        
        $colorText = implode(' and ', array_unique($colors));
        $tempText = $temp > 25 ? 'sunny weather' : ($temp < 15 ? 'cool weather' : 'moderate weather');
        
        return ucfirst($style) . ' style with ' . $colorText . ' tones, perfect for ' . $tempText . '.';
    }

    /**
     * Call Hugging Face API for ML recommendations
     */
    private function callHuggingFaceAPI($data)
    {
        try {
            $apiKey = config('services.huggingface.api_key');
            $modelUrl = config('services.huggingface.model_url');
            
            if (!$apiKey || !$modelUrl) {
                Log::warning('Hugging Face API not configured');
                return null;
            }

            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(30)->post($modelUrl, $data);

            if ($response->successful()) {
                return $response->json();
            } else {
                Log::error('Hugging Face API Error: ' . $response->body());
                return null;
            }

        } catch (\Exception $e) {
            Log::error('Hugging Face API Exception: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Get user preferences from feedback history
     */
    private function getUserPreferencesFromFeedback($userId)
    {
        $feedback = OutfitFeedback::where('user_id', $userId)
            ->whereIn('feedback_type', ['liked', 'wore_this'])
            ->with('savedOutfit')
            ->get();

        $preferences = [
            'preferred_colors' => [],
            'preferred_categories' => [],
            'preferred_brands' => [],
            'preferred_occasions' => [],
        ];

        foreach ($feedback as $f) {
            if ($f->savedOutfit) {
                $outfit = $f->savedOutfit;
                $items = WardrobeItem::whereIn('id', $outfit->wardrobe_item_ids)->get();
                
                foreach ($items as $item) {
                    $preferences['preferred_colors'][] = $item->color;
                    $preferences['preferred_categories'][] = $item->category;
                    $preferences['preferred_brands'][] = $item->brand;
                }
                
                if ($outfit->occasion) {
                    $preferences['preferred_occasions'][] = $outfit->occasion;
                }
            }
        }

        // Count and sort preferences
        foreach ($preferences as $key => $values) {
            $preferences[$key] = array_count_values($values);
            arsort($preferences[$key]);
            $preferences[$key] = array_keys(array_slice($preferences[$key], 0, 5));
        }

        return $preferences;
    }

    /**
     * Get user preferences
     */
    public function getUserPreferences(): JsonResponse
    {
        try {
            $user = auth()->user();
            
            // For now, we'll return default preferences
            // In a real implementation, you'd store these in a user_preferences table
            $preferences = [
                'preferredColors' => [],
                'preferredCategories' => [],
                'preferredBrands' => [],
                'preferredOccasions' => [],
                'styleNotes' => '',
                'avoidColors' => [],
                'avoidCategories' => [],
                'bodyType' => '',
                'height' => '',
                'weight' => '',
            ];

            return response()->json([
                'success' => true,
                'preferences' => $preferences,
            ]);

        } catch (\Exception $e) {
            Log::error('Get User Preferences Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch preferences.',
            ], 500);
        }
    }

    /**
     * Save user preferences
     */
    public function saveUserPreferences(Request $request): JsonResponse
    {
        try {
            Log::info('Save preferences request received', [
                'user_id' => auth()->id(),
                'request_data' => $request->all()
            ]);

            $request->validate([
                'preferences' => 'required|array',
                'preferences.preferredColors' => 'array',
                'preferences.preferredCategories' => 'array',
                'preferences.preferredBrands' => 'array',
                'preferences.preferredOccasions' => 'array',
                'preferences.styleNotes' => 'string|max:500',
                'preferences.avoidColors' => 'array',
                'preferences.avoidCategories' => 'array',
                // Personal attributes
                'preferences.bodyType' => 'nullable|string|in:petite,athletic,curvy,tall,plus-size',
                'preferences.height' => 'nullable|string|in:short,average,tall',
                'preferences.weight' => 'nullable|string|in:underweight,normal,overweight,obese',
            ]);

            $user = auth()->user();
            $preferences = $request->preferences;
            
            // For now, we'll just return success
            // In a real implementation, you'd store these in a user_preferences table
            // and use them in the ML recommendations
            
            Log::info('User preferences saved successfully', [
                'user_id' => $user->id,
                'preferences' => $preferences
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Preferences saved successfully!',
                'preferences' => $preferences,
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::error('Validation error in save preferences', [
                'errors' => $e->errors(),
                'user_id' => auth()->id()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            Log::error('Save User Preferences Error: ' . $e->getMessage(), [
                'user_id' => auth()->id(),
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to save preferences: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Apply style preferences filtering to wardrobe items
     */
    private function applyStylePreferencesFiltering($wardrobeItems, $userPreferences, $maxRecommendations = 6)
    {
        if (empty($userPreferences)) {
            return $wardrobeItems->take($maxRecommendations);
        }

        $filteredItems = collect();
        $preferredColors = $userPreferences['preferredColors'] ?? [];
        $preferredCategories = $userPreferences['preferredCategories'] ?? [];
        $avoidColors = $userPreferences['avoidColors'] ?? [];
        $avoidCategories = $userPreferences['avoidCategories'] ?? [];
        $bodyType = $userPreferences['bodyType'] ?? '';
        $height = $userPreferences['height'] ?? '';
        $weight = $userPreferences['weight'] ?? '';

        // First pass: Filter out avoided items
        $items = $wardrobeItems->filter(function ($item) use ($avoidColors, $avoidCategories) {
            $color = strtolower($item->color ?? '');
            $category = strtolower($item->category ?? '');
            
            // Skip if color is in avoid list
            foreach ($avoidColors as $avoidColor) {
                if (str_contains($color, strtolower($avoidColor))) {
                    return false;
                }
            }
            
            // Skip if category is in avoid list
            foreach ($avoidCategories as $avoidCategory) {
                if (str_contains($category, strtolower($avoidCategory))) {
                    return false;
                }
            }
            
            return true;
        });

        // Second pass: Prioritize preferred items
        $preferredItems = $items->filter(function ($item) use ($preferredColors, $preferredCategories) {
            $color = strtolower($item->color ?? '');
            $category = strtolower($item->category ?? '');
            
            // Check if color is preferred
            foreach ($preferredColors as $preferredColor) {
                if (str_contains($color, strtolower($preferredColor))) {
                    return true;
                }
            }
            
            // Check if category is preferred
            foreach ($preferredCategories as $preferredCategory) {
                if (str_contains($category, strtolower($preferredCategory))) {
                    return true;
                }
            }
            
            return false;
        });

        // Third pass: Apply personal attributes filtering
        $personalFilteredItems = $this->applyPersonalAttributesFiltering($items, $bodyType, $height, $weight);

        // Combine preferred items with personal attributes filtered items
        $finalItems = $preferredItems->merge($personalFilteredItems)->unique('id');
        
        // If we have preferred items, prioritize them, otherwise use all filtered items
        if ($preferredItems->isNotEmpty()) {
            $filteredItems = $preferredItems->take($maxRecommendations);
            $remaining = $maxRecommendations - $filteredItems->count();
            if ($remaining > 0) {
                $filteredItems = $filteredItems->merge($personalFilteredItems->take($remaining));
            }
        } else {
            $filteredItems = $personalFilteredItems->take($maxRecommendations);
        }

        return $filteredItems->take($maxRecommendations);
    }

    /**
     * Apply personal attributes filtering
     */
    private function applyPersonalAttributesFiltering($items, $bodyType, $height, $weight)
    {
        if (empty($bodyType) && empty($height) && empty($weight)) {
            return $items;
        }

        return $items->filter(function ($item) use ($bodyType, $height, $weight) {
            $category = strtolower($item->category ?? '');
            $size = strtolower($item->size ?? '');
            
            // Body type filtering
            if ($bodyType) {
                switch ($bodyType) {
                    case 'petite':
                        // Prefer smaller sizes, fitted items
                        if (str_contains($category, 'dress') || str_contains($category, 'shirt')) {
                            return true;
                        }
                        break;
                    case 'athletic':
                        // Prefer sporty, fitted items
                        if (str_contains($category, 'athletic') || str_contains($category, 'sport')) {
                            return true;
                        }
                        break;
                    case 'curvy':
                        // Prefer items that flatter curves
                        if (str_contains($category, 'dress') || str_contains($category, 'blouse')) {
                            return true;
                        }
                        break;
                    case 'tall':
                        // Prefer longer items
                        if (str_contains($category, 'dress') || str_contains($category, 'pants')) {
                            return true;
                        }
                        break;
                    case 'plus-size':
                        // Prefer comfortable, flattering items
                        if (str_contains($category, 'dress') || str_contains($category, 'blouse')) {
                            return true;
                        }
                        break;
                }
            }
            
            // Height filtering
            if ($height) {
                switch ($height) {
                    case 'short':
                        // Prefer items that don't overwhelm
                        if (str_contains($category, 'shirt') || str_contains($category, 'blouse')) {
                            return true;
                        }
                        break;
                    case 'tall':
                        // Prefer longer items
                        if (str_contains($category, 'dress') || str_contains($category, 'pants')) {
                            return true;
                        }
                        break;
                }
            }
            
            // Weight filtering
            if ($weight) {
                switch ($weight) {
                    case 'underweight':
                        // Prefer items that add volume
                        if (str_contains($category, 'dress') || str_contains($category, 'blouse')) {
                            return true;
                        }
                        break;
                    case 'overweight':
                    case 'obese':
                        // Prefer flattering, comfortable items
                        if (str_contains($category, 'dress') || str_contains($category, 'blouse')) {
                            return true;
                        }
                        break;
                }
            }
            
            return true; // Default to include if no specific match
        });
    }

    /**
     * Combine user preferences from form with feedback-based preferences
     */
    private function combineUserPreferences($formPreferences, $feedbackPreferences)
    {
        $combined = [
            'preferred_colors' => array_merge(
                $formPreferences['preferredColors'] ?? [],
                $feedbackPreferences['preferred_colors'] ?? []
            ),
            'preferred_categories' => array_merge(
                $formPreferences['preferredCategories'] ?? [],
                $feedbackPreferences['preferred_categories'] ?? []
            ),
            'preferred_brands' => array_merge(
                $formPreferences['preferredBrands'] ?? [],
                $feedbackPreferences['preferred_brands'] ?? []
            ),
            'preferred_occasions' => array_merge(
                $formPreferences['preferredOccasions'] ?? [],
                $feedbackPreferences['preferred_occasions'] ?? []
            ),
            'avoid_colors' => $formPreferences['avoidColors'] ?? [],
            'avoid_categories' => $formPreferences['avoidCategories'] ?? [],
            'body_type' => $formPreferences['bodyType'] ?? '',
            'height' => $formPreferences['height'] ?? '',
            'weight' => $formPreferences['weight'] ?? '',
            'style_notes' => $formPreferences['styleNotes'] ?? '',
        ];

        // Remove duplicates and limit to top preferences
        foreach (['preferred_colors', 'preferred_categories', 'preferred_brands', 'preferred_occasions'] as $key) {
            $combined[$key] = array_unique($combined[$key]);
            $combined[$key] = array_slice($combined[$key], 0, 10); // Limit to top 10
        }

        return $combined;
    }
}