import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { expect, it, vi } from "vitest";
import { CameraLenteCampos } from "@/components/CameraLenteCampos";
import { CAMERA_LENTE_VAZIA, comCameraLente } from "@/lib/cameraLente";

it("os quatro campos têm rótulo, começam em Livre e trocar um preserva os outros", async () => {
  const onChange = vi.fn();
  const valor = { ...CAMERA_LENTE_VAZIA, focal: "50" };
  render(<CameraLenteCampos valor={valor} onChange={onChange} />);
  for (const rotulo of ["Câmera", "Lente", "Distância focal", "Abertura"]) expect(screen.getByLabelText(rotulo)).toBeInTheDocument();
  expect(screen.getByLabelText("Câmera")).toHaveValue("");
  expect(screen.getByLabelText("Distância focal")).toHaveValue("50");
  await userEvent.selectOptions(screen.getByLabelText("Lente"), "anamorfica");
  expect(onChange).toHaveBeenCalledWith({ camera: "", lente: "anamorfica", focal: "50", abertura: "" });
  expect(comCameraLente("rua à noite", onChange.mock.calls[0][0])).toMatch(/anamorphic lens.*50mm/);
});
