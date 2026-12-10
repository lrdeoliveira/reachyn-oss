package video

import "testing"

// Confirma o contrato do OmniHuman (validado e2e 2026-07-13): input = {image_url, audio_url,
// output_resolution}, imagem como STRING singular, Extra aplicado.
func TestBuildKieLipSyncInput(t *testing.T) {
	spec := KieVideoSpec{
		RefsField:  "image_url",
		RefsSingle: true,
		AudioField: "audio_url",
		Extra:      map[string]any{"output_resolution": "720"},
	}
	in := buildKieLipSyncInput("https://s3/x.jpg", "https://s3/a.mp3", spec)

	if in["image_url"] != "https://s3/x.jpg" {
		t.Fatalf("image_url errado: %v", in["image_url"])
	}
	if in["audio_url"] != "https://s3/a.mp3" {
		t.Fatalf("audio_url errado: %v", in["audio_url"])
	}
	if in["output_resolution"] != "720" {
		t.Fatalf("extra output_resolution ausente: %v", in["output_resolution"])
	}
	// imagem singular = STRING, nunca array (retrato único do talking-head).
	if _, isSlice := in["image_url"].([]string); isSlice {
		t.Fatal("image_url deveria ser string singular, veio array")
	}
}
