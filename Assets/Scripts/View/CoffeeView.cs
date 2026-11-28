using UnityEngine;
using UnityEngine.UI;

public class CoffeeView : MonoBehaviour
{
    [SerializeField] 
    private Text CoffeeQuestion;

    [SerializeField] 
    private Controller Controller;

    [SerializeField] 
    private Question Ask;

    private static string NoCoffeeLink = "https://verlema.life/EggO/NoVirtualCoffee/";

    private void OnEnable()
    {
        CoffeeQuestion.text = Ask.GetText();
    }

    public void Buy()
    {
        Analytics.StartPurchase(Saver.LastPastLevel);

#if UNITY_WEBGL && !UNITY_EDITOR
        WebGLBridge.ShowPayments(Mathf.Clamp(Saver.LastPastLevel + 1, 3, 7));
#else
        Debug.Log("Purchases are available in the EggOAccount WebGL build.");
#endif    

        Close();
    }

    public void NoBuy()
    {
        Analytics.RefusePurchase(Saver.LastPastLevel);

#if UNITY_WEBGL && !UNITY_EDITOR
        WebGLBridge.Open(NoCoffeeLink);
#else
        Application.OpenURL(NoCoffeeLink);
#endif    

        Close();
    }

    public void Close()
    {
        Controller.BackToMenu();
        gameObject.SetActive(false);
    }
}
