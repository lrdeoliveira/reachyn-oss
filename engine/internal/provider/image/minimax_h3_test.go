package image

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

// h3Server — falso /v1/images/*: guarda o último pedido e responde o que o teste mandar.
func h3Server(t *testing.T, status int, resp string) (*Client, *struct {
	Path, Auth string
	Body       map[string]any
}) {
	t.Helper()
	got := &struct {
		Path, Auth string
		Body       map[string]any
	}{}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		got.Path, got.Auth = r.URL.Path, r.Header.Get("Authorization")
		b, _ := io.ReadAll(r.Body)
		_ = json.Unmarshal(b, &got.Body)
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(status)
		_, _ = io.WriteString(w, resp)
	}))
	t.Cleanup(srv.Close)
	c := New("chave-teste")
	c.minimaxBase = srv.URL
	return c, got
}

const h3OK = `{"created":1,"data":[{"url":"https://cdn.exemplo/img.jpg","size":"2048x2048","revised_prompt":"x"}],"output_format":"jpeg"}`

func TestMinimaxH3TextToImage(t *testing.T) {
	c, got := h3Server(t, 200, h3OK)
	url, err := c.MinimaxH3Image(context.Background(), "MiniMax-H3-Image", "uma raposa", "4:5", "", nil)
	if err != nil || url != "https://cdn.exemplo/img.jpg" {
		t.Fatalf("url=%q err=%v", url, err)
	}
	if got.Path != "/v1/images/generations" || got.Auth != "Bearer chave-teste" {
		t.Fatalf("path=%q auth=%q", got.Path, got.Auth)
	}
	b := got.Body
	if b["model"] != "MiniMax-H3-Image" || b["aspect_ratio"] != "4:5" || b["area"] != "2K" || b["response_format"] != "url" {
		t.Fatalf("corpo inesperado: %v", b)
	}
	if _, ok := b["size"]; ok {
		t.Fatalf("size não pode ir junto de aspect_ratio/area (400 na doc): %v", b)
	}
	if _, ok := b["images"]; ok {
		t.Fatalf("t2i não leva images: %v", b)
	}
	if !strings.Contains(b["prompt"].(string), "uma raposa") || !strings.Contains(b["prompt"].(string), "35mm film grain") {
		t.Fatalf("prompt sem o texto/boost: %v", b["prompt"])
	}
}

func TestMinimaxH3HighspeedModelDefaultAndInvalid(t *testing.T) {
	c, got := h3Server(t, 200, h3OK)
	if _, err := c.MinimaxH3Image(context.Background(), "MiniMax-H3-Image-Highspeed", "p", "1:1", "", nil); err != nil {
		t.Fatal(err)
	}
	if got.Body["model"] != "MiniMax-H3-Image-Highspeed" {
		t.Fatalf("model=%v", got.Body["model"])
	}
	if _, err := c.MinimaxH3Image(context.Background(), "", "p", "1:1", "", nil); err != nil || got.Body["model"] != "MiniMax-H3-Image" {
		t.Fatalf("model vazio deveria virar o padrão: %v %v", got.Body["model"], err)
	}
	if _, err := c.MinimaxH3Image(context.Background(), "MiniMax-H3-Image-Foo", "p", "1:1", "", nil); gerr.KindOf(err) != gerr.Config {
		t.Fatalf("modelo fora do enum deveria ser Config: %v", err)
	}
}

func TestMinimaxH3WithReferenceUsesEditsEndpoint(t *testing.T) {
	c, got := h3Server(t, 200, h3OK)
	if _, err := c.MinimaxH3Image(context.Background(), "MiniMax-H3-Image", "mesma cena", "16:9", "", []string{"https://s3.exemplo/a.png", "https://s3.exemplo/b.png"}); err != nil {
		t.Fatal(err)
	}
	if got.Path != "/v1/images/edits" {
		t.Fatalf("com referência deve ir pro /edits, foi %q", got.Path)
	}
	imgs, _ := got.Body["images"].([]any)
	if len(imgs) != 2 || imgs[0].(map[string]any)["image_url"] != "https://s3.exemplo/a.png" {
		t.Fatalf("images=%v", got.Body["images"])
	}
}

func TestMinimaxH3CapsReferencesAt16(t *testing.T) {
	c, got := h3Server(t, 200, h3OK)
	refs := make([]string, 20)
	for i := range refs {
		refs[i] = "https://s3.exemplo/r.png"
	}
	if _, err := c.MinimaxH3Image(context.Background(), "", "p", "1:1", "", refs); err != nil {
		t.Fatal(err)
	}
	if n := len(got.Body["images"].([]any)); n != 16 {
		t.Fatalf("deveria cortar em 16 referências, mandou %d", n)
	}
}

func TestAspectH3(t *testing.T) {
	for in, want := range map[string]string{
		"1:1": "1:1", "9:16": "9:16", "4:5": "4:5", "21:9": "21:9", "3:1": "3:1",
		"4:1": "1:1", "1:4": "1:1", "": "1:1", "abc": "1:1", "0:5": "1:1", "16:9:1": "1:1", "400:3": "1:1",
	} {
		if got := aspectH3(in); got != want {
			t.Errorf("aspectH3(%q)=%q, queria %q", in, got, want)
		}
	}
}

func TestMinimaxH3ErrorClassification(t *testing.T) {
	casos := []struct {
		name   string
		status int
		body   string
		want   gerr.Kind
	}{
		{"saldo 402", 402, `{"type":"error","error":{"type":"insufficient_balance_error","message":"insufficient balance (1008)","http_code":"402"}}`, gerr.Quota},
		{"plano sem o modelo 2068", 402, `{"type":"error","error":{"message":"the current plan tier does not support this model (2068)"}}`, gerr.Quota},
		{"limite do M Plan 429", 429, `{"type":"error","error":{"type":"rate_limit_error","message":"M Plan usage limit reached (2056)","http_code":"429"}}`, gerr.Quota},
		{"IPM 429 é transitório", 429, `{"type":"error","error":{"type":"rate_limit_error","message":"too many images per minute (1002)","http_code":"429"}}`, gerr.Transient},
		{"parâmetro 400", 400, `{"type":"error","error":{"type":"bad_request_error","message":"invalid size (2013)","http_code":"400"}}`, gerr.Config},
		{"auth 401", 401, `{"type":"error","error":{"type":"authorized_error","message":"login fail (1004)","http_code":"401"}}`, gerr.Config},
		{"moderação 422", 422, `{"type":"error","error":{"type":"unprocessable_entity_error","message":"input contains sensitive content (1026)","http_code":"422"}}`, gerr.Config},
		{"servidor 500", 500, `{"type":"error","error":{"type":"server_error","message":"internal error (1000)","http_code":"500"}}`, gerr.Transient},
		{"corpo não-JSON", 502, `<html>bad gateway</html>`, gerr.Transient},
	}
	for _, tc := range casos {
		t.Run(tc.name, func(t *testing.T) {
			c, _ := h3Server(t, tc.status, tc.body)
			_, err := c.MinimaxH3Image(context.Background(), "", "p", "1:1", "", nil)
			if err == nil {
				t.Fatal("esperava erro")
			}
			if k := gerr.KindOf(err); k != tc.want {
				t.Fatalf("classe=%v, queria %v (err=%v)", k, tc.want, err)
			}
		})
	}
}

func TestMinimaxH3PerImageErrorOn200(t *testing.T) {
	c, _ := h3Server(t, 200, `{"data":[{"error":{"code":"1027","message":"output image failed content safety check"}}]}`)
	_, err := c.MinimaxH3Image(context.Background(), "", "p", "1:1", "", nil)
	if gerr.KindOf(err) != gerr.Config {
		t.Fatalf("moderação por imagem deveria ser Config: %v", err)
	}
	c, _ = h3Server(t, 200, `{"data":[{"error":{"code":"1008","message":"insufficient balance"}}]}`)
	if _, err = c.MinimaxH3Image(context.Background(), "", "p", "1:1", "", nil); gerr.KindOf(err) != gerr.Quota {
		t.Fatalf("saldo por imagem deveria ser Quota: %v", err)
	}
	c, _ = h3Server(t, 200, `{"data":[]}`)
	if _, err = c.MinimaxH3Image(context.Background(), "", "p", "1:1", "", nil); err == nil {
		t.Fatal("sem imagem deveria dar erro")
	}
}

func TestMinimaxH3NoKey(t *testing.T) {
	c := New("")
	if _, err := c.MinimaxH3Image(context.Background(), "", "p", "1:1", "", nil); gerr.KindOf(err) != gerr.Config {
		t.Fatalf("sem chave deveria ser Config: %v", err)
	}
}

func TestMinimaxH3ConfigErrorGoesToClientWithoutProvider(t *testing.T) {
	// Config vai LITERAL ao cliente (api.writeErr): Error() não pode citar o provedor.
	for _, status := range []int{400, 401, 422} {
		c, _ := h3Server(t, status, `{"error":{"message":"MiniMax rejected it (2013)"}}`)
		_, err := c.MinimaxH3Image(context.Background(), "", "p", "1:1", "", nil)
		if strings.Contains(strings.ToLower(err.Error()), "minimax") {
			t.Fatalf("status %d: mensagem pública cita o provedor: %q", status, err.Error())
		}
		if !strings.Contains(gerr.Detail(err), "MiniMax rejected it") {
			t.Fatalf("status %d: o log interno perdeu o erro do provedor: %q", status, gerr.Detail(err))
		}
	}
}

func TestIsMinimaxH3Image(t *testing.T) {
	for in, want := range map[string]bool{"MiniMax-H3-Image": true, "MiniMax-H3-Image-Highspeed": true, "image-01": false, "mmx-h3-image": false, "": false} {
		if IsMinimaxH3Image(in) != want {
			t.Errorf("IsMinimaxH3Image(%q) != %v", in, want)
		}
	}
}
