<?php

require_once 'vendor/autoload.php';

use App\Models\User;
use App\Models\WardrobeItem;
use App\Http\Controllers\AIRecommenderController;
use Illuminate\Http\Request;

echo "=== AI Wardrobe Recommender Validity Check ===\n\n";

// 1. Check if models exist and are properly configured
echo "1. Checking Models...\n";
try {
    $user = new User();
    $wardrobeItem = new WardrobeItem();
    echo "✅ User and WardrobeItem models loaded successfully\n";
} catch (Exception $e) {
    echo "❌ Model loading failed: " . $e->getMessage() . "\n";
}

// 2. Check if AI Controller can be instantiated
echo "\n2. Checking AI Controller...\n";
try {
    $controller = new AIRecommenderController();
    echo "✅ AIRecommenderController instantiated successfully\n";
} catch (Exception $e) {
    echo "❌ Controller instantiation failed: " . $e->getMessage() . "\n";
}

// 3. Check if required methods exist
echo "\n3. Checking Controller Methods...\n";
$requiredMethods = [
    'getRecommendations',
    'saveOutfit', 
    'getSavedOutfits',
    'submitFeedback',
    'getUserPreferences',
    'saveUserPreferences'
];

foreach ($requiredMethods as $method) {
    if (method_exists($controller, $method)) {
        echo "✅ Method '$method' exists\n";
    } else {
        echo "❌ Method '$method' missing\n";
    }
}

// 4. Check private helper methods
echo "\n4. Checking Helper Methods...\n";
$helperMethods = [
    'applyWeatherFiltering',
    'applyStylePreferencesFiltering',
    'generateWeatherBasedRecommendations',
    'createOutfitCombination',
    'callHuggingFaceAPI',
    'getUserPreferencesFromFeedback'
];

foreach ($helperMethods as $method) {
    if (method_exists($controller, $method)) {
        echo "✅ Helper method '$method' exists\n";
    } else {
        echo "❌ Helper method '$method' missing\n";
    }
}

// 5. Check configuration
echo "\n5. Checking Configuration...\n";
$config = include 'config/services.php';
if (isset($config['huggingface'])) {
    echo "✅ Hugging Face configuration exists\n";
    if (!empty($config['huggingface']['api_key'])) {
        echo "✅ Hugging Face API key configured\n";
    } else {
        echo "⚠️  Hugging Face API key not set\n";
    }
} else {
    echo "❌ Hugging Face configuration missing\n";
}

// 6. Check environment variables
echo "\n6. Checking Environment Variables...\n";
$envFile = file_get_contents('.env');
if (strpos($envFile, 'HUGGINGFACE_API_KEY') !== false) {
    echo "✅ HUGGINGFACE_API_KEY found in .env\n";
} else {
    echo "❌ HUGGINGFACE_API_KEY missing from .env\n";
}

if (strpos($envFile, 'HUGGINGFACE_MODEL_URL') !== false) {
    echo "✅ HUGGINGFACE_MODEL_URL found in .env\n";
} else {
    echo "❌ HUGGINGFACE_MODEL_URL missing from .env\n";
}

// 7. Check database tables
echo "\n7. Checking Database Tables...\n";
try {
    $pdo = new PDO('sqlite:database/database.sqlite');
    $tables = ['saved_outfits', 'outfit_feedback', 'wardrobe_items'];
    
    foreach ($tables as $table) {
        $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='$table'");
        if ($stmt->fetch()) {
            echo "✅ Table '$table' exists\n";
        } else {
            echo "❌ Table '$table' missing\n";
        }
    }
} catch (Exception $e) {
    echo "⚠️  Could not check database tables: " . $e->getMessage() . "\n";
}

echo "\n=== Validity Check Complete ===\n";
