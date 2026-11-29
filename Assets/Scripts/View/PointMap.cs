using DG.Tweening;
using TMPro;
using UnityEngine;
using UnityEngine.UI;

public class PointMap : MonoBehaviour
{
    [SerializeField] private int ID;
    [SerializeField] private Button ActiveEggO;
    [SerializeField] private Image PastEggO;
    [SerializeField] private TextMeshProUGUI Text;
    [SerializeField] private Pulsation Pulsation;
    [SerializeField, Min(0)] private float fadeDuration = 0.5f;

    // Some existing prefabs intentionally leave Button.targetGraphic unset.
    private Image ActiveImage => ActiveEggO.image != null
        ? ActiveEggO.image : ActiveEggO.GetComponent<Image>();

    public Sequence ShowSequence(int completedLevel)
    {
        ResetEggO();
        bool completed = ID <= completedLevel;
        ActiveEggO.gameObject.SetActive(true);
        ActiveImage.enabled = !completed || PastEggO == null;
        if (PastEggO != null)
        {
            // Completed characters fade in at their normal brightness. Blocking the
            // map during its reveal must not add a second disabled-state tint.
            var completedButton = PastEggO.GetComponent<Button>();
            if (completedButton != null)
            {
                var colors = completedButton.colors;
                colors.disabledColor = colors.normalColor;
                completedButton.colors = colors;
                PastEggO.CrossFadeColor(colors.normalColor * colors.colorMultiplier, 0f, true, true);
            }
            PastEggO.gameObject.SetActive(completed);
        }
        Text.gameObject.SetActive(completed);

        var sequence = DOTween.Sequence().Pause();
        sequence.Append((completed && PastEggO != null ? PastEggO : ActiveImage)
            .DOFade(1f, fadeDuration).SetEase(Ease.Linear));
        if (completed) sequence.Append(Text.DOFade(1f, fadeDuration).SetEase(Ease.Linear));
        return sequence;
    }

    public Sequence UnlockSequence(int completedLevel)
    {
        var sequence = DOTween.Sequence().Pause();
        if (ID != completedLevel + 1) return sequence;
        sequence.AppendCallback(() => Text.gameObject.SetActive(true));
        sequence.Append(Text.DOFade(1f, fadeDuration).SetEase(Ease.Linear));
        sequence.Join(DOTween.To(() => ActiveImage.canvasRenderer.GetColor(),
            color => ActiveImage.canvasRenderer.SetColor(color),
            ActiveEggO.colors.normalColor * ActiveEggO.colors.colorMultiplier,
            fadeDuration).SetEase(Ease.Linear));
        sequence.AppendCallback(() =>
        {
            ActiveEggO.interactable = true;
            ActiveImage.CrossFadeColor(ActiveEggO.colors.normalColor * ActiveEggO.colors.colorMultiplier,
                0f, true, true);
            Pulsation.enabled = true;
        });
        return sequence;
    }

    public Sequence HideSequence()
    {
        ActiveEggO.interactable = false;
        Pulsation.enabled = false;
        var sequence = DOTween.Sequence().Pause();
        var image = PastEggO != null && PastEggO.gameObject.activeSelf ? PastEggO : ActiveImage;
        sequence.Append(image.DOFade(0f, fadeDuration).SetEase(Ease.Linear));
        if (Text.gameObject.activeSelf)
            sequence.Append(Text.DOFade(0f, fadeDuration).SetEase(Ease.Linear));
        return sequence;
    }

    public void ResetEggO()
    {
        // Only clickable levels use the normal tint. Keep locked icons dimmed
        // independently of the alpha used by their reveal/hide animations.
        if (ActiveEggO.targetGraphic == null) ActiveEggO.targetGraphic = ActiveImage;
        ActiveEggO.transition = Selectable.Transition.ColorTint;
        Pulsation.enabled = false;
        ActiveEggO.interactable = false;
        ActiveImage.CrossFadeColor(ActiveEggO.colors.disabledColor * ActiveEggO.colors.colorMultiplier,
            0f, true, true);
        Text.gameObject.SetActive(false);
        SetAlpha(ActiveImage, 0f);
        SetAlpha(PastEggO, 0f);
        SetAlpha(Text, 0f);
    }

    // Keep the serialized callback slot: scene instances override later OnClick
    // indices. Controller/HideSequence own input locking AFTER a level is accepted.
    // Disabling here would strand the button when sign-in/purchase is canceled.
    public void Disable()
    {
    }

    private static void SetAlpha(Graphic graphic, float alpha)
    {
        if (graphic == null) return;
        var color = graphic.color;
        color.a = alpha;
        graphic.color = color;
    }

    private void OnDisable() => ResetEggO();
}
