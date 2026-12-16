<?php
$dir = __DIR__; $mode = json_decode(@file_get_contents("$dir/mode.json"), true) ?: [];
if (strpos($_SERVER['REQUEST_URI'], '/tts') === 0) {
  file_put_contents(__DIR__ . '/hits_tts', ((int)@file_get_contents(__DIR__ . '/hits_tts')) + 1);
  $fmt = $_SERVER['HTTP_X_MICROSOFT_OUTPUTFORMAT'] ?? '';
  $d = str_repeat("\x00\x01", 16000 * 2);
  header('Content-Type: audio/wav');
  echo 'RIFF' . pack('V', 36 + strlen($d)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', strlen($d)) . $d;
  exit;
}
$which = strpos($_SERVER['REQUEST_URI'], '/gemini') === 0 ? 'gemini' : 'azure';
file_put_contents("$dir/hits_$which", ((int)@file_get_contents("$dir/hits_$which")) + 1);
$st = (int)($mode[$which] ?? 200);
header('Content-Type: application/json'); http_response_code($st);
if ($which === 'gemini') {
  if ($st === 429) { echo json_encode(['error'=>['code'=>429,'message'=>'You exceeded your current quota. Quota exceeded for metric generate_content_free_tier_requests, limit: 500','details'=>[['@type'=>'type.googleapis.com/google.rpc.RetryInfo','retryDelay'=>'19380s']]]]); exit; }
  if ($st !== 200) { echo json_encode(['error'=>['message'=>"mock error $st"]]); exit; }
  $out = ['pronunciation'=>81,'completeness'=>100,'fluency'=>77,'words'=>[['word'=>'Please','errorType'=>'None','accuracy'=>90]]];
  echo json_encode(['candidates'=>[['content'=>['parts'=>[['text'=>json_encode($out)]]]]],'usageMetadata'=>['promptTokenCount'=>300,'candidatesTokenCount'=>80,'promptTokensDetails'=>[['modality'=>'AUDIO','tokenCount'=>200],['modality'=>'TEXT','tokenCount'=>100]]]]);
} else {
  if ($st === 429) { header('Retry-After: 30'); echo '{"error":{"code":"429","message":"Too many requests"}}'; exit; }
  if ($st !== 200) { echo "{\"error\":\"mock $st\"}"; exit; }
  echo json_encode(['RecognitionStatus'=>'Success','DisplayText'=>'Please','NBest'=>[['PronunciationAssessment'=>['AccuracyScore'=>88,'CompletenessScore'=>100,'FluencyScore'=>90],
    'Words'=>[['Word'=>'please','Offset'=>5000000,'Duration'=>3000000,'PronunciationAssessment'=>['AccuracyScore'=>88,'ErrorType'=>'None']]]]]]);
}
