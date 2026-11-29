using System.Collections.Generic;
using UnityEngine;
using UnityEngine.EventSystems;
using UnityEngine.UI;

// Resolve the topmost UI hit every frame: a stationary pointer must also react
// when a level unlocks, a modal opens, or a screen stops accepting input.
[DisallowMultipleComponent]
[RequireComponent(typeof(Controller))]
public sealed class WebGLButtonCursor : MonoBehaviour
{
    private readonly List<RaycastResult> Hits = new List<RaycastResult>();
    private Controller Owner;
    private PointerEventData Pointer;
    private EventSystem PointerSystem;
    private bool Hand;
    private bool Initialized;

    private void Awake() => Owner = GetComponent<Controller>();

    private void LateUpdate()
    {
        SetHand(IsOverButton());
    }

    private bool IsOverButton()
    {
        var system = EventSystem.current;
        if (!Application.isFocused || !Input.mousePresent || Input.touchCount > 0 || system == null ||
            Owner == null || !Owner.isActiveAndEnabled || Owner.IsAccountModalOpen) return false;
        Vector2 position = Input.mousePosition;
        if (position.x < 0 || position.y < 0 || position.x >= Screen.width || position.y >= Screen.height)
            return false;
        if (PointerSystem != system)
        {
            PointerSystem = system;
            Pointer = new PointerEventData(system);
        }
        Pointer.Reset();
        Pointer.position = position;
        Hits.Clear();
        system.RaycastAll(Pointer, Hits);
        if (Hits.Count == 0) return false;
        // Raycasting respects blocking panels; IsInteractable also checks parent
        // CanvasGroups. Include toggles and sliders used by shared audio controls.
        var control = Hits[0].gameObject.GetComponentInParent<Selectable>();
        return control != null && control.isActiveAndEnabled && control.IsInteractable();
    }

    private void SetHand(bool hand)
    {
        if (Initialized && Hand == hand) return;
        Initialized = true;
        Hand = hand;
        WebGLBridge.SetPointerCursor(hand);
    }

    private void OnDisable() => SetHand(false);
    private void OnApplicationFocus(bool focused)
    {
        if (!focused) SetHand(false);
    }
}
